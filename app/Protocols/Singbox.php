<?php

namespace App\Protocols;

use App\Utils\Helper;

class Singbox
{
    public $flag = 'sing-box';
    private $servers;
    private $user;
    private $config;
    private $internalOutbounds = [];
    private $emoji;
    private string $version;
    private bool $legacy;

    /** 保存订阅用户、节点列表和客户端选项。 */
    public function __construct($user, $servers, bool|array|null $options = null)
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->emoji = $options === true;
    }

    /** 按客户端要求生成订阅内容。 */
    public function handle()
    {
        $appName = config('v2board.app_name', 'V2Board');

        // flag 只指定订阅格式时，从 User-Agent 中读取内核版本。
        $pattern = '~sing-box[ /]+v?(\d+(?:\.\d+)*)~i';
        if (!preg_match($pattern, (string) request()->input('flag'), $matches)) {
            preg_match($pattern, request()->userAgent() ?? '', $matches);
        }
        $this->version = $matches[1] ?? '0';
        $this->legacy = version_compare($this->version, '1.12', '<');
        $this->config = $this->loadConfig($this->version);
        $this->internalOutbounds = [];
        $proxies = $this->buildProxies($this->emoji);
        $this->config['outbounds'] = $this->addProxies($proxies);
        $user = $this->user;

        return response()->json($this->config, 200, [
            'subscription-userinfo' => sprintf('upload=%d; download=%d; total=%d; expire=%d',
                $user['u'], $user['d'], $user['transfer_enable'], $user['expired_at'] ?? 0),
            'profile-update-interval' => '24',
            'Profile-Title' => 'base64:' . base64_encode($appName),
            'Content-Disposition' => "attachment;filename*=UTF-8''" . rawurlencode($appName),
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** 按内核版本选择模板，1.11 专用模板缺失时沿用旧版配置。 */
    protected function loadConfig(string $version): array
    {
        $name = $this->legacy ? 'sing-box.old.json' : 'sing-box.json';
        $customConfig = resource_path("rules/custom.{$name}");
        $defaultConfig = resource_path("rules/default.{$name}");
        $config11 = resource_path('rules/custom11.sing-box.json');
        if (preg_match('/^1\.11\b/', $version) && is_file($config11)) {
            $customConfig = $config11;
        }

        $jsonData = file_get_contents(is_file($customConfig) ? $customConfig : $defaultConfig);
        return json_decode($jsonData, true, 512, JSON_THROW_ON_ERROR);
    }

    /** 按节点协议生成用户可选的出站配置。 */
    protected function buildProxies($emoji)
    {
        $proxies = [];

        foreach ($this->servers as $item) {
            if ($item['type'] === 'v2node') {
                $item['type'] = $item['protocol'];
            }
            $item['network'] ??= 'tcp';
            // 避免将不支持的传输或加密方式当成普通 TCP 节点下发。
            if (in_array(strtolower($item['network']), ['kcp', 'mkcp', 'xhttp', 'splithttp'], true)) {
                continue;
            }
            if ($item['type'] === 'vless' && !empty($item['encryption']) && $item['encryption'] !== 'none') {
                continue;
            }

            $item['network_settings'] = array_replace_recursive($item['networkSettings'] ?? [], $item['network_settings'] ?? []);
            $item['tls_settings'] = array_replace($item['tlsSettings'] ?? [], $item['tls_settings'] ?? []);
            $item['name'] = $emoji ? Helper::addEmoji($item['name']) : $item['name'];

            switch ($item['type']) {
                case 'shadowsocks':
                    $ssConfig = $this->buildShadowsocks($this->user['uuid'], $item);
                    $proxies[] = $ssConfig;
                    break;
                case 'trojan':
                    $trojanConfig = $this->buildTrojan($this->user['uuid'], $item);
                    $proxies[] = $trojanConfig;
                    break;
                case 'vmess':
                    $vmessConfig = $this->buildVmess($this->user['uuid'], $item);
                    $proxies[] = $vmessConfig;
                    break;
                case 'vless':
                    $vlessConfig = $this->buildVless($this->user['uuid'], $item);
                    $proxies[] = $vlessConfig;
                    break;
                case 'tuic':
                    $tuicConfig = $this->buildTuic($this->user['uuid'], $item);
                    $proxies[] = $tuicConfig;
                    break;
                case 'anytls':
                    if (!$this->legacy) {
                        $proxies[] = $this->buildAnyTLS($this->user['uuid'], $item);
                    }
                    break;
                case 'hysteria':
                    $hysteriaConfig = (int) ($item['version'] ?? 1) === 2
                        ? $this->buildHysteria2($this->user['uuid'], $item)
                        : $this->buildHysteria($this->user['uuid'], $item);
                    $proxies[] = $hysteriaConfig;
                    break;
                case 'hysteria2':
                    $hysteria2Config = $this->buildHysteria2($this->user['uuid'], $item);
                    $proxies[] = $hysteria2Config;
                    break;
            }
        }

        return $proxies;
    }

    /** 填充选择器和测速组，内部出站仅用于转发。 */
    protected function addProxies($proxies)
    {
        $names = array_column($proxies, 'tag');
        $economy = array_filter($names, fn ($name) => !preg_match('/\([1-9].*X\)/', $name));

        foreach ($this->config['outbounds'] as &$outbound) {
            $tag = $outbound['tag'] ?? '';
            $type = $outbound['type'];
            if ($type === 'urltest' && $tag === 'AUTO-ECO') {
                $extra = $economy;
            } elseif (($type === 'selector' && (in_array($tag, ['Proxy', '节点选择'], true) || str_starts_with($tag, '#')))
                || ($type === 'urltest' && in_array($tag, ['AUTO', '自动选择'], true))) {
                $extra = $names;
            } else {
                continue;
            }
            $outbound['outbounds'] = array_values(array_unique(array_merge($outbound['outbounds'] ?? [], $extra)));
        }
        unset($outbound);

        // 只为本次生成的节点及 ShadowTLS 内部出站指定解析器，保留模板原有设置。
        $generated = array_merge($proxies, array_values($this->internalOutbounds));
        if (!$this->legacy) {
            foreach ($generated as &$proxy) {
                $proxy['domain_resolver'] = 'local';
            }
            unset($proxy);
        }
        return array_merge($this->config['outbounds'], $generated);
    }

    /** 生成 Shadowsocks 节点及其插件配置。 */
    protected function buildShadowsocks($password, $server)
    {
        if (strpos($server['cipher'], '2022-blake3') !== false) {
            $length = $server['cipher'] === '2022-blake3-aes-128-gcm' ? 16 : 32;
            $serverKey = Helper::getServerKey($server['created_at'], $length);
            $userKey = Helper::uuidToBase64($password, $length);
            $password = "{$serverKey}:{$userKey}";
        }
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'shadowsocks';
        $array['server'] = $server['host'];
        $array['server_port'] = (int) $server['port'];
        $array['method'] = $server['cipher'];
        $array['password'] = $password;
        $tlsSettings = $server['tls_settings'] ?? [];
        if ((int) ($server['tls'] ?? 0) === 3 && ($tlsSettings['plugin'] ?? null) === 'shadow-tls') {
            $shadowTls = $this->buildShadowTlsOutbound($server);
            $this->internalOutbounds[$shadowTls['tag']] = $shadowTls;
            $array['detour'] = $shadowTls['tag'];
        } elseif (isset($server['obfs']) && $server['obfs'] === 'http') {
            $array['plugin'] = 'obfs-local';
            $plugin_opts_parts = [];
            $plugin_opts_parts[] = "obfs=" . $server['obfs'];
            if (isset($server['obfs-host'])) {
                $plugin_opts_parts[] = "obfs-host=" . $server['obfs-host'];
            }
            if (isset($server['obfs-path'])) {
                $plugin_opts_parts[] = "path=" . $server['obfs-path'];
            }
            $array['plugin_opts'] = implode(';', $plugin_opts_parts);
        } else if ((($server['network'] ?? null) == 'http') && (isset($server['network_settings']['Host']) || isset($server['network_settings']['headers']['Host']))) {
            $array['plugin'] = 'obfs-local';
            $plugin_opts_parts = [];
            $plugin_opts_parts[] = "obfs=http";
            $networkSettings = $server['network_settings'];
            $plugin_opts_parts[] = "obfs-host=" . ($networkSettings['headers']['Host'] ?? $networkSettings['Host']);
            $plugin_opts_parts[] = "path=" . ($networkSettings['path'] ?? '/');

            $array['plugin_opts'] = implode(';', $plugin_opts_parts);
        }
        return $array;
    }

    /** 生成仅用于 Shadowsocks 转发的 ShadowTLS 出站。 */
    protected function buildShadowTlsOutbound($server)
    {
        $tlsSettings = $server['tls_settings'] ?? [];
        $shadowTls = trim((string)($tlsSettings['shadow_tls'] ?? ''));
        $shadowTlsFirst = trim(explode(';', $shadowTls)[0] ?? '');
        $shadowTlsSni = trim(explode(':', $shadowTlsFirst)[0] ?? '');
        if ($shadowTlsSni === '') {
            $shadowTlsSni = $server['host'];
        }

        return [
            'tag' => $this->buildShadowTlsOutboundTag($server),
            'type' => 'shadowtls',
            'server' => $server['host'],
            'server_port' => (int) $server['port'],
            'version' => (int)($tlsSettings['shadow_tls_version'] ?? 2),
            'password' => $tlsSettings['shadow_tls_password'] ?? '',
            'tls' => [
                'enabled' => true,
                'server_name' => $shadowTlsSni,
                'utls' => [
                    'enabled' => true,
                    'fingerprint' => !empty($tlsSettings['fingerprint']) ? $tlsSettings['fingerprint'] : 'chrome',
                ],
            ],
        ];
    }

    /** 为 ShadowTLS 内部出站分配独立标签。 */
    protected function buildShadowTlsOutboundTag($server)
    {
        if (isset($server['id'])) {
            return 'shadowtls-' . $server['id'];
        }

        return 'shadowtls-' . substr(md5(($server['host'] ?? '') . ':' . ($server['port'] ?? '') . ':' . ($server['name'] ?? '')), 0, 12);
    }

    /** 生成 VMess 节点并兼容旧版传输和 TLS 字段。 */
    protected function buildVmess($uuid, $server)
    {
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'vmess';
        $array['server'] = $server['host'];
        $array['server_port'] = (int) $server['port'];
        $array['uuid'] = $uuid;
        $array['security'] = 'auto';
        $array['alter_id'] = 0;

        if (!empty($server['tls'])) {
            $tlsConfig = [];
            $tlsConfig['enabled'] = true;
            $tlsSettings = $server['tls_settings'] ?? $server['tlsSettings'] ?? [];
            $tlsConfig['insecure'] = ($tlsSettings['allow_insecure'] ?? ($tlsSettings['allowInsecure'] ?? 0)) == 1 ? true : false;
            $tlsConfig['server_name'] = $tlsSettings['server_name'] ?? $tlsSettings['serverName'] ?? '';
            $array['tls'] = $tlsConfig;
        }
        if ($server['network'] === 'tcp') {
            $tcpSettings = $server['network_settings'] ?? $server['networkSettings'] ?? [];
            if (isset($tcpSettings['header']['type']) && $tcpSettings['header']['type'] == 'http') $array['transport']['type'] = $tcpSettings['header']['type'];
            if (isset($tcpSettings['header']['request']['headers']['Host'])) $array['transport']['host'] = $tcpSettings['header']['request']['headers']['Host'];
            if (isset($tcpSettings['header']['request']['path'][0])) $array['transport']['path'] = $tcpSettings['header']['request']['path'][0];
        }
        if ($server['network'] === 'ws') {
            $array['transport']['type'] ='ws';
            $wsSettings = $server['network_settings'] ?? $server['networkSettings'] ?? [];
            $array['transport']['path'] = $wsSettings['path'] ?? '/';
            if (isset($wsSettings['headers']['Host']) && !empty($wsSettings['headers']['Host'])) $array['transport']['headers'] = ['Host' => (array) $wsSettings['headers']['Host']];
            $array['transport']['max_early_data'] = 2048;
            $array['transport']['early_data_header_name'] = 'Sec-WebSocket-Protocol';
        }
        if ($server['network'] === 'grpc') {
            $array['transport']['type'] ='grpc';
            $grpcSettings = $server['network_settings'] ?? $server['networkSettings'] ?? [];
            if (isset($grpcSettings['serviceName'])) $array['transport']['service_name'] = $grpcSettings['serviceName'];
        }

        if ($server['network'] === 'httpupgrade') {
            $settings = $server['network_settings'];
            $array['transport'] = array_filter([
                'type' => 'httpupgrade',
                'host' => $settings['host'] ?? $settings['headers']['Host'] ?? null,
                'path' => $settings['path'] ?? '/',
            ]);
        }
        if (isset($array['tls'])) {
            $this->applyEch($array['tls'], $tlsSettings);
        }
        return $array;
    }

    /** 生成 VLESS 节点及其传输和 Reality 参数。 */
    protected function buildVless($password, $server)
    {
        $array = [
            "type" => "vless",
            "tag" => $server['name'],
            "server" => $server['host'],
            "server_port" => (int) $server['port'],
            "uuid" => $password,
            "packet_encoding" => "xudp"
        ];

        $tlsSettings = $server['tls_settings'] ?? [];

        if (!empty($server['tls'])) {
            $tlsConfig = [];
            $tlsConfig['enabled'] = true;
            $array['flow'] = !empty($server['flow']) ? $server['flow'] : "";
            $tlsSettings = $server['tls_settings'] ?? [];
            if ($server['tls_settings']) {
                $tlsConfig['insecure'] = ($tlsSettings['allow_insecure'] ?? 0) == 1 ? true : false;
                $tlsConfig['server_name'] = $tlsSettings['server_name'] ?? null;
                if (($server['tls'] ?? 0) == 2) {
                    $tlsConfig['reality'] = [
                        'enabled' => true,
                        'public_key' => $tlsSettings['public_key'],
                        'short_id' => $tlsSettings['short_id'] ?? ''
                    ];
                }
                $fingerprints = $tlsSettings['fingerprint'] ?? 'chrome';
                $tlsConfig['utls'] = [
                    "enabled" => true,
                    "fingerprint" => $fingerprints
                ];
            }
            $array['tls'] = $tlsConfig;
        }

        if ($server['network'] === 'tcp') {
            $tcpSettings = $server['network_settings'];
            if (isset($tcpSettings['header']['type']) && $tcpSettings['header']['type'] == 'http') $array['transport']['type'] = $tcpSettings['header']['type'];
            if (isset($tcpSettings['header']['request']['headers']['Host'])) $array['transport']['host'] = $tcpSettings['header']['request']['headers']['Host'];
            if (isset($tcpSettings['header']['request']['path'][0])) $array['transport']['path'] = $tcpSettings['header']['request']['path'][0];
        }
        if ($server['network'] === 'ws') {
            $array['transport']['type'] ='ws';
            if ($server['network_settings']) {
                $wsSettings = $server['network_settings'];
                if (isset($wsSettings['path']) && !empty($wsSettings['path'])) $array['transport']['path'] = $wsSettings['path'];
                if (isset($wsSettings['headers']['Host']) && !empty($wsSettings['headers']['Host'])) $array['transport']['headers'] = ['Host' => (array) $wsSettings['headers']['Host']];
                $array['transport']['max_early_data'] = 2048;
                $array['transport']['early_data_header_name'] = 'Sec-WebSocket-Protocol';
            }
        }
        if ($server['network'] === 'grpc') {
            $array['transport']['type'] ='grpc';
            if ($server['network_settings']) {
                $grpcSettings = $server['network_settings'];
                if (isset($grpcSettings['serviceName'])) $array['transport']['service_name'] = $grpcSettings['serviceName'];
            }
        }

        if ($server['network'] === 'httpupgrade') {
            $settings = $server['network_settings'];
            $array['transport'] = array_filter([
                'type' => 'httpupgrade',
                'host' => $settings['host'] ?? $settings['headers']['Host'] ?? null,
                'path' => $settings['path'] ?? '/',
            ]);
        }
        if (isset($array['tls'])) {
            $this->applyEch($array['tls'], $tlsSettings);
        }
        return $array;
    }

    /** 生成 Trojan 节点及其传输和 TLS 参数。 */
    protected function buildTrojan($password, $server)
    {
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'trojan';
        $array['server'] = $server['host'];
        $array['server_port'] = (int) $server['port'];
        $array['password'] = $password;

        $tlsSettings = $server['tls_settings'] ?? [];
        $array['tls'] = [
            'enabled' => true,
            'insecure' => ($server['allow_insecure'] ?? ($tlsSettings['allow_insecure'] ?? 0)) == 1 ? true : false,
            'server_name' => $server['server_name'] ?? ($tlsSettings['server_name'] ?? '')
        ];

        if(isset($server['network']) && in_array($server['network'], ["grpc", "ws"])){
            $array['transport']['type'] = $server['network'];
            // grpc配置
            if($server['network'] === "grpc" && isset($server['network_settings']['serviceName'])) {
                $array['transport']['service_name'] = $server['network_settings']['serviceName'];
            }
            // ws配置
            if($server['network'] === "ws") {
                if(isset($server['network_settings']['path'])) {
                    $array['transport']['path'] = $server['network_settings']['path'] ?? '/';
                }
                if(isset($server['network_settings']['headers']['Host'])){
                    $array['transport']['headers'] = ['Host' => (array) $server['network_settings']['headers']['Host']];
                }
                $array['transport']['max_early_data'] = 2048;
                $array['transport']['early_data_header_name'] = 'Sec-WebSocket-Protocol';
            }
        }

        if ($server['network'] === 'httpupgrade') {
            $settings = $server['network_settings'];
            $array['transport'] = array_filter([
                'type' => 'httpupgrade',
                'host' => $settings['host'] ?? $settings['headers']['Host'] ?? null,
                'path' => $settings['path'] ?? '/',
            ]);
        }
        if (isset($array['tls'])) {
            $this->applyEch($array['tls'], $tlsSettings);
        }
        return $array;
    }

    /** 生成 TUIC 节点及其连接参数。 */
    protected function buildTuic($password, $server)
    {
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'tuic';
        $array['server'] = $server['host'];
        $array['server_port'] = (int) $server['port'];
        $array['uuid'] = $password;
        $array['password'] = $password;
        $array['congestion_control'] = $server['congestion_control'] ?? 'cubic';
        $array['udp_relay_mode'] = $server['udp_relay_mode'] ?? 'native';
        $array['zero_rtt_handshake'] = !empty($server['zero_rtt_handshake']);

        $tlsSettings = $server['tls_settings'] ?? [];
        $array['tls'] = [
            'enabled' => true,
            'insecure' => ($server['insecure'] ?? ($tlsSettings['allow_insecure'] ?? 0)) == 1 ? true : false,
            'alpn' => ['h3'],
            'disable_sni' => !empty($server['disable_sni']),
        ];
        $array['tls']['server_name'] = $server['server_name'] ?? ($tlsSettings['server_name'] ?? '');

        return $array;
    }

    /** 生成 AnyTLS 节点及其 TLS 参数。 */
    protected function buildAnyTLS($password, $server)
    {
        $array = [];
        $array['tag'] = $server['name'];
        $array['type'] = 'anytls';
        $array['server'] = $server['host'];
        $array['server_port'] = (int) $server['port'];
        $array['password'] = $password;

        $tlsSettings = $server['tls_settings'] ?? [];
        $tlsConfig = [
            'enabled' => true,
            'insecure' => ($server['insecure'] ?? ($tlsSettings['allow_insecure'] ?? 0)) == 1 ? true : false,
            'alpn' => [
                'h2',
                'http/1.1',
            ],
            'server_name' => $server['server_name'] ?? ($tlsSettings['server_name'] ?? '')
        ];
        if ($server['tls_settings']) {
            if (($server['tls'] ?? 0) == 2) {
                $tlsConfig['reality'] = [
                    'enabled' => true,
                    'public_key' => $tlsSettings['public_key'],
                    'short_id' => $tlsSettings['short_id'] ?? ''
                ];
            }
            $tlsConfig['utls'] = [
                "enabled" => true,
                "fingerprint" => $tlsSettings['fingerprint'] ?? 'chrome'
            ];
        }
        $array['tls'] = $tlsConfig;

        if ($server['network'] === 'tcp') {
            $tcpSettings = $server['network_settings'];
            if (isset($tcpSettings['header']['type']) && $tcpSettings['header']['type'] == 'http') $array['transport']['type'] = $tcpSettings['header']['type'];
            if (isset($tcpSettings['header']['request']['headers']['Host'])) $array['transport']['host'] = $tcpSettings['header']['request']['headers']['Host'];
            if (isset($tcpSettings['header']['request']['path'][0])) $array['transport']['path'] = $tcpSettings['header']['request']['path'][0];
        }
        if ($server['network'] === 'ws') {
            $array['transport']['type'] ='ws';
            if ($server['network_settings']) {
                $wsSettings = $server['network_settings'];
                if (isset($wsSettings['path']) && !empty($wsSettings['path'])) $array['transport']['path'] = $wsSettings['path'];
                if (isset($wsSettings['headers']['Host']) && !empty($wsSettings['headers']['Host'])) $array['transport']['headers'] = ['Host' => (array) $wsSettings['headers']['Host']];
                $array['transport']['max_early_data'] = 2048;
                $array['transport']['early_data_header_name'] = 'Sec-WebSocket-Protocol';
            }
        }
        if ($server['network'] === 'grpc') {
            $array['transport']['type'] ='grpc';
            if ($server['network_settings']) {
                $grpcSettings = $server['network_settings'];
                if (isset($grpcSettings['serviceName'])) $array['transport']['service_name'] = $grpcSettings['serviceName'];
            }
        }
        if ($server['network'] === 'httpupgrade') {
            $settings = $server['network_settings'];
            $array['transport'] = array_filter([
                'type' => 'httpupgrade',
                'host' => $settings['host'] ?? $settings['headers']['Host'] ?? null,
                'path' => $settings['path'] ?? '/',
            ]);
        }
        if (isset($array['tls'])) {
            $this->applyEch($array['tls'], $tlsSettings);
        }
        return $array;
    }

    /** 根据节点配置附加 Cloudflare 或自定义 ECH 参数。 */
    private function applyEch(array &$tls, array $settings): void
    {
        if ($this->legacy) {
            return;
        }

        if (($settings['ech'] ?? '') === 'cloudflare') {
            $tls['ech'] = ['enabled' => true, 'query_server_name' => 'cloudflare-ech.com'];
        } elseif (($settings['ech'] ?? '') === 'custom' && !empty($settings['ech_config'])) {
            $tls['ech'] = ['enabled' => true, 'config' => (array) $settings['ech_config']];
        }
    }

    /** 内核支持跳跃端口时下发端口列表，否则只下发首个端口。 */
    private function hysteriaPorts(array $server, string $minVersion): array
    {
        $ports = array_map('trim', explode(',', (string) ($server['mport'] ?? $server['port'])));
        $multiple = count($ports) > 1 || str_contains($ports[0], '-');
        if ($multiple && version_compare($this->version, $minVersion, '>=')) {
            return ['server_ports' => str_replace('-', ':', $ports), 'hop_interval' => '30s'];
        }
        return ['server_port' => (int) $ports[0]];
    }

    /** 按用户限速生成 Hysteria 1 节点。 */
    protected function buildHysteria($password, $server)
    {
        $limit = $this->user['speed_limit'] ?? 0;
        $array = [
            'tag' => $server['name'],
            'type' => 'hysteria',
            'server' => $server['host'],
            'auth_str' => $password,
            'up_mbps' => $limit ? min($server['down_mbps'], $limit) : $server['down_mbps'],
            'down_mbps' => $limit ? min($server['up_mbps'], $limit) : $server['up_mbps'],
            'disable_mtu_discovery' => true,
            'tls' => [
                'enabled' => true,
                'insecure' => (bool) ($server['insecure'] ?? $server['tls_settings']['allow_insecure'] ?? 0),
                'server_name' => $server['server_name'] ?? $server['tls_settings']['server_name'] ?? '',
            ],
        ];
        $array += $this->hysteriaPorts($server, '1.12');
        if (!empty($server['obfs_password'])) {
            $array['obfs'] = $server['obfs_password'];
        }
        return $array;
    }

    /** 生成 Hysteria 2 节点及其端口与混淆配置。 */
    protected function buildHysteria2($password, $server)
    {
        $array = [
            'tag' => $server['name'],
            'type' => 'hysteria2',
            'password' => $password,
            'server' => $server['host'],
        ];

        $array += $this->hysteriaPorts($server, '1.11');
        $tlsSettings = $server['tls_settings'] ?? [];
        $array['tls'] = [
            'enabled' => true,
            'insecure' => ($server['insecure'] ?? $tlsSettings['allow_insecure'] ?? 0) == 1 ? true : false,
            'server_name' => $server['server_name'] ?? $tlsSettings['server_name'] ?? ''
        ];

        if (!empty($server['obfs_password'])) {
            $array['obfs']['type'] = $server['obfs'] ?? 'salamander';
            $array['obfs']['password'] = $server['obfs_password'];
        }

        return $array;
    }
}

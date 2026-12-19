<?php

namespace App\Protocols;

use App\Utils\Helper;

class Singbox
{
    public $flag = 'sing-box';
    private $servers;
    private $user;
    private $config;
    private array $internalOutbounds = [];
    private array $usedTags = [];
    private $emoji;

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
        // flag 只指定订阅格式时，从 User-Agent 中读取内核版本。
        $pattern = '~(?<![\w-])sing(?:-?box)?[ /]+v?(\d+(?:\.\d+)*)~i';
        if (!preg_match($pattern, (string) request()->input('flag'), $matches)) {
            preg_match($pattern, request()->userAgent() ?? '', $matches);
        }
        if (isset($matches[1]) && version_compare($matches[1], '1.13', '<')) {
            return response()->json(['message' => 'Please upgrade sing-box to version 1.13 or later.'], 400);
        }

        $appName = config('v2board.app_name', 'V2Board');
        $this->config = $this->loadConfig();
        $this->internalOutbounds = [];
        $reserved = array_merge($this->config['outbounds'], $this->config['endpoints'] ?? []);
        $this->usedTags = array_fill_keys(array_column($reserved, 'tag'), true);
        [$proxies, $economy] = $this->buildProxies();
        $this->config['outbounds'] = $this->addProxies($proxies, $economy);
        $user = $this->user;

        return response()->json($this->config, 200, [
            'subscription-userinfo' => sprintf('upload=%d; download=%d; total=%d; expire=%d',
                $user['u'], $user['d'], $user['transfer_enable'], $user['expired_at'] ?? 0),
            'profile-update-interval' => '24',
            'Profile-Title' => 'base64:' . base64_encode($appName),
            'Content-Disposition' => "attachment;filename*=UTF-8''" . rawurlencode($appName),
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** 优先使用自定义模板。 */
    private function loadConfig(): array
    {
        $custom = resource_path('rules/custom.sing-box.json');
        $jsonData = file_get_contents(is_file($custom) ? $custom : resource_path('rules/default.sing-box.json'));
        return json_decode($jsonData, true, 512, JSON_THROW_ON_ERROR);
    }

    /** 模板、内部转发和可选节点共用同一个标签空间。 */
    private function uniqueTag(string $name): string
    {
        $tag = $name;
        for ($i = 2; isset($this->usedTags[$tag]); $i++) {
            $tag = "{$name} ({$i})";
        }
        $this->usedTags[$tag] = true;
        return $tag;
    }

    /** 按节点协议生成出站，经济组优先使用后台配置的倍率。 */
    private function buildProxies(): array
    {
        $proxies = [];
        $economy = [];
        $uuid = $this->user['uuid'];

        foreach ($this->servers as $item) {
            if ($item['type'] === 'v2node') {
                $item['type'] = $item['protocol'];
            }
            $item['network'] = strtolower($item['network'] ?? 'tcp');
            if (in_array($item['network'], ['kcp', 'mkcp', 'xhttp', 'splithttp'], true)) {
                continue;
            }
            if ($item['type'] === 'vless' && !empty($item['encryption']) && $item['encryption'] !== 'none') {
                continue;
            }

            $item['network_settings'] = array_replace_recursive($item['networkSettings'] ?? [], $item['network_settings'] ?? []);
            $item['tls_settings'] = array_replace($item['tlsSettings'] ?? [], $item['tls_settings'] ?? []);
            if ($item['type'] === 'anytls' && ($item['network'] !== 'tcp'
                || ($item['network_settings']['header']['type'] ?? 'none') !== 'none')) {
                continue;
            }

            $proxy = match ($item['type']) {
                'shadowsocks' => $this->buildShadowsocks($uuid, $item),
                'trojan' => $this->buildTrojan($uuid, $item),
                'vmess' => $this->buildVmess($uuid, $item),
                'vless' => $this->buildVless($uuid, $item),
                'tuic' => $this->buildTuic($uuid, $item),
                'anytls' => $this->buildAnyTLS($uuid, $item),
                'hysteria' => (int) ($item['version'] ?? 1) === 2
                    ? $this->buildHysteria2($uuid, $item)
                    : null,
                'hysteria2' => $this->buildHysteria2($uuid, $item),
                default => null,
            };
            if ($proxy === null) {
                continue;
            }
            if (isset($proxy['tls']) && !$this->applyTlsSettings($proxy['tls'], $item)) {
                continue;
            }
            if (in_array($item['type'], ['vmess', 'vless', 'trojan'], true)) {
                $transport = $this->buildTransport($item['network'], $item['network_settings']);
                if ($transport !== null) {
                    $proxy['transport'] = $transport;
                }
            }

            $name = $proxy['tag'];
            $proxy['tag'] = $this->uniqueTag($this->emoji ? Helper::addEmoji($name) : $name);
            $proxies[] = $proxy;
            $rate = $item['rate'] ?? null;
            if (!is_numeric($rate)) {
                $rate = preg_match('/\((\d+(?:\.\d+)?)X\)/i', $name, $matches) ? $matches[1] : 1;
            }
            if ($rate <= 1) {
                $economy[] = $proxy['tag'];
            }
        }

        return [$proxies, $economy];
    }

    /** 填充选择器和测速组，内部出站仅用于转发。 */
    private function addProxies(array $proxies, array $economy): array
    {
        $names = array_column($proxies, 'tag');
        $outbounds = $this->config['outbounds'];
        // 仅移除没有候选节点的经济组，保留自定义模板预设的成员。
        if (!$economy) {
            $outbounds = array_filter($outbounds, fn ($group) =>
                $group['type'] !== 'urltest' || ($group['tag'] ?? '') !== 'AUTO-ECO' || !empty($group['outbounds'])
            );
        }
        $removedEconomy = count($outbounds) !== count($this->config['outbounds']);
        foreach ($outbounds as &$outbound) {
            $tag = $outbound['tag'] ?? '';
            $type = $outbound['type'];
            if ($removedEconomy && isset($outbound['outbounds'])) {
                $outbound['outbounds'] = array_values(array_diff($outbound['outbounds'], ['AUTO-ECO']));
                if (($outbound['default'] ?? null) === 'AUTO-ECO') {
                    unset($outbound['default']);
                }
            }
            if ($type === 'urltest' && $tag === 'AUTO-ECO') {
                $extra = $economy;
            } elseif (($type === 'selector' && ($tag === 'Proxy' || str_starts_with($tag, '#')))
                || ($type === 'urltest' && $tag === 'AUTO')) {
                $extra = $names;
            } else {
                continue;
            }
            $outbound['outbounds'] = array_values(array_unique(array_merge($outbound['outbounds'] ?? [], $extra)));
            // 避免客户端用无节点的直连配置覆盖原有订阅。
            if (!$outbound['outbounds']) {
                abort(503, 'No compatible sing-box nodes available');
            }
        }
        unset($outbound);

        // 只为本次生成的节点及 ShadowTLS 内部出站指定解析器，保留模板原有设置。
        $generated = array_merge($proxies, $this->internalOutbounds);
        foreach ($generated as &$proxy) {
            $proxy['domain_resolver'] = 'local';
        }
        unset($proxy);
        return array_merge($outbounds, $generated);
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
            $this->internalOutbounds[] = $shadowTls;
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
            'tag' => $this->uniqueTag($this->buildShadowTlsOutboundTag($server)),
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

    /** VMess、VLESS 和 Trojan 使用相同的 V2Ray 传输字段。 */
    private function buildTransport(string $network, array $settings): ?array
    {
        if ($network === 'tcp' && ($settings['header']['type'] ?? '') === 'http') {
            $network = 'http';
            $settings = $settings['header']['request'] ?? [];
        }
        $hosts = (array) ($settings['host'] ?? $settings['headers']['Host'] ?? $settings['Host'] ?? []);
        $hosts = array_map('trim', array_filter($hosts, 'is_string'));
        $hosts = array_values(array_filter($hosts, fn ($host) => $host !== ''));
        $path = $settings['path'] ?? '/';
        if (is_array($path)) {
            $path = $path[0] ?? '/';
        }

        return match ($network) {
            'http' => array_filter(['type' => 'http', 'host' => $hosts, 'path' => $path]),
            'httpupgrade' => array_filter(['type' => 'httpupgrade', 'host' => $hosts[0] ?? null, 'path' => $path]),
            'grpc' => array_filter(['type' => 'grpc', 'service_name' => $settings['serviceName'] ?? null]),
            'ws' => array_filter([
                'type' => 'ws',
                'path' => $path,
                'headers' => $hosts ? ['Host' => $hosts] : null,
                'max_early_data' => 2048,
                'early_data_header_name' => 'Sec-WebSocket-Protocol',
            ]),
            default => null,
        };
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

        return $array;
    }

    /** 无法按节点要求校验证书或加载 ECH 配置时，跳过该节点。 */
    private function applyTlsSettings(array &$tls, array $server): bool
    {
        if (!empty($tls['reality'])) {
            return true;
        }
        if (!$this->applyCertificate($tls, $server)) {
            return false;
        }

        $settings = $server['tls_settings'];
        $mode = $settings['ech'] ?? '';
        if ($mode === 'cloudflare') {
            $tls['ech'] = ['enabled' => true, 'query_server_name' => 'cloudflare-ech.com'];
        } elseif ($mode === 'custom') {
            $config = $this->echConfig($settings['ech_config'] ?? '');
            if ($config === null) {
                return false;
            }
            $tls['ech'] = ['enabled' => true, 'config' => $config];
        }
        return true;
    }

    /** 面板保存整张证书的指纹，sing-box 1.13 起支持的是公钥指纹。 */
    private function applyCertificate(array &$tls, array $server): bool
    {
        $settings = $server['tls_settings'];
        $pin = $settings['pinned_peer_cert_sha256'] ?? '';
        $pinned = !is_string($pin) || trim($pin) !== '';
        if (!$pinned && ($settings['cert_mode'] ?? '') !== 'remote') {
            return true;
        }

        $tls['insecure'] = false;
        $pem = $settings['tls_cert'] ?? '';
        if (!is_string($pem) || !str_starts_with($pem, '-----BEGIN CERTIFICATE-----')) {
            return !$pinned;
        }
        $cert = @openssl_x509_read($pem);
        if (!$cert) {
            return false;
        }
        if ($pinned && openssl_x509_fingerprint($cert, 'sha256') !== Helper::getTlsCertificateFingerprint($server)) {
            return false;
        }

        $key = openssl_pkey_get_public($cert);
        $details = $key ? openssl_pkey_get_details($key) : false;
        if (!$details) {
            return false;
        }
        $encoded = str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $details['key']);
        $der = base64_decode($encoded, true);
        if ($der === false) {
            return false;
        }
        $tls['certificate_public_key_sha256'] = [base64_encode(hash('sha256', $der, true))];
        return true;
    }

    /** 将面板的单条 ECHConfig 或已有的 ECHConfigList 统一输出为 PEM。 */
    private function echConfig(string|array $config): ?array
    {
        $begin = '-----BEGIN ECH CONFIGS-----';
        $end = '-----END ECH CONFIGS-----';
        $encoded = str_replace([$begin, $end], '', implode("\n", (array) $config));
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) < 4) {
            return null;
        }
        if (str_starts_with($bytes, "\xfe\x0d")) {
            if (unpack('n', $bytes, 2)[1] !== strlen($bytes) - 4) {
                return null;
            }
            $bytes = pack('n', strlen($bytes)) . $bytes;
        }
        if (unpack('n', $bytes)[1] !== strlen($bytes) - 2) {
            return null;
        }
        return [$begin, ...str_split(base64_encode($bytes), 64), $end];
    }

    /** 跳跃端口列表中的单个端口也必须写成范围。 */
    private function hysteriaPorts(array $server): array
    {
        $ports = array_map('trim', explode(',', (string) ($server['mport'] ?? $server['port'])));
        if (count($ports) === 1 && !str_contains($ports[0], '-')) {
            return ['server_port' => (int) $ports[0]];
        }
        $ranges = array_map(fn ($port) => str_contains($port, '-')
            ? str_replace('-', ':', $port)
            : "{$port}:{$port}", $ports);
        return ['server_ports' => $ranges, 'hop_interval' => '30s'];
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

        $array += $this->hysteriaPorts($server);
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

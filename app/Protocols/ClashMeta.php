<?php

namespace App\Protocols;

use App\Utils\Helper;
use Symfony\Component\Yaml\Yaml;

class ClashMeta
{
    public $flag = 'clashmeta';
    private $servers;
    private $user;
    private $emoji;

    /** 保存订阅用户、节点列表和 Emoji 开关。 */
    public function __construct($user, $servers, $emoji = false)
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->emoji = $emoji;
    }

    /** 根据客户端版本、节点和策略组生成订阅配置。 */
    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;
        $emoji = (bool) $this->emoji;

        $userAgent = request()->userAgent() ?? '';

        // clash-verge/v1.7.7 clash-verge/v2.0.3 clash-verge/v2.2.1-alpha
        if (preg_match('/clash-verge\/v?([\w\.\-]+)/i', $userAgent, $matches)) {
            if (version_compare($matches[1], '2.4', '<')) return $this->handleOldClient();
        } elseif (preg_match('/clash-nyanpasu\/v?([\w\.\-]+)/i', $userAgent, $matches)) {
            if (version_compare($matches[1], '1.9.9', '<')) return $this->handleOldClient();
        } elseif (preg_match('/Stash\/?([\w\.\-]+)/i', $userAgent, $matches)) {
            if (version_compare($matches[1], '3.1.0', '<')) return $this->handleOldClient();
        } elseif (preg_match('/ClashMetaForAndroid\/?([\w\.\-]+)/i', $userAgent, $matches)) {
            if (version_compare($matches[1], '2.11.15', '<')) return $this->handleOldClient();
        }
        // 未识别 clash 版本

        $upload = $user['u'] ?? 0;
        $download = $user['d'] ?? 0;
        $total = $user['transfer_enable'] ?? 0;
        $expire = $user['expired_at'] ?? 0;
        $appName = config('v2board.app_name', 'V2Board');
        $uuid = $user['uuid'] ?? '';

        $config = Yaml::parseFile($this->template('clash.yaml'));

        $proxy = [];
        $proxies = [];

        foreach ($servers as $item) {
            //  处理 v2node 协议
            if (($item['type'] ?? null) === 'v2node' && isset($item['protocol'])) {
                $item['type'] = $item['protocol'];
            }

            // Emoji 处理
            $item['name'] = $emoji ? Helper::addEmoji($item['name']) : $item['name'];

            // 提前过滤不支持的传输协议 (Mihomo 不支持 mKCP XHTTP)
            $network = $item['network'] ?? 'tcp';

            if (in_array($network, ['kcp', 'xhttp'])) {
                continue;
            }

            $proxyItem = [];

            switch ($item['type']) {
                case 'shadowsocks':
                    $proxyItem = self::buildShadowsocks($uuid, $item);
                    break;
                case 'vmess':
                    $proxyItem = self::buildVmess($uuid, $item);
                    break;
                case 'vless':
                    $proxyItem = self::buildVless($uuid, $item);
                    break;
                case 'trojan':
                    $proxyItem = self::buildTrojan($uuid, $item);
                    break;
                case 'tuic':
                    $proxyItem = self::buildTuic($uuid, $item);
                    break;
                case 'anytls':
                    $proxyItem = self::buildAnyTLS($uuid, $item);
                    break;
                case 'hysteria':
                    // 旧表以 version 区分协议，只下发 Hysteria 2。
                    if ((int) ($item['version'] ?? 1) === 2) {
                        $proxyItem = self::buildHysteria2($uuid, $item);
                    }
                    break;
                case 'hysteria2':
                    $proxyItem = self::buildHysteria2($uuid, $item);
                    break;
            }

            if (!empty($proxyItem)) {
                $proxy[] = $proxyItem;
                $proxies[] = $item['name'];
            }
        }

        // 订阅信息节点
        $uploadGb = round($upload / (1024*1024*1024), 2);
        $downloadGb = round($download / (1024*1024*1024), 2);
        $totalGb = round($total / (1024*1024*1024), 2);
        $expiredDate = $expire === 0 ? 'Long-term' : date('Y-m-d H:i:s', $expire);

        $subsInfo1 = "↑: {$uploadGb}GB ↓: {$downloadGb}GB TOT: {$totalGb}GB";
        $subsInfo2 = "Expires at: {$expiredDate}";

        $proxy[] = [
            "name" => $subsInfo1,
            "type" => "vmess",
            "server" => "127.0.0.1",
            "port" => 1,
            "uuid" => $uuid,
            "alterId" => 0,
            "cipher" => "auto"
        ];
        $proxy[] = [
            "name" => $subsInfo2,
            "type" => "vmess",
            "server" => "127.0.0.1",
            "port" => 1,
            "uuid" => $uuid,
            "alterId" => 0,
            "cipher" => "auto"
        ];

        // 仅用于 Info 组的代理列表
        $subsProxies = [$subsInfo1, $subsInfo2];

        // 合并代理
        $config['proxies'] = array_merge($config['proxies'] ?? [], $proxy);

        // 过滤出不包含倍率的节点用于自动经济组
        $proxies_economy = array_filter($proxies, function ($v) { return !preg_match('/\([1-9].*X\)/', $v); });

        // 处理策略组
        if (!empty($config['proxy-groups'])) {
            foreach ($config['proxy-groups'] ?? [] as $k => $v) {
                if (!isset($config['proxy-groups'][$k]['proxies']) || !is_array($config['proxy-groups'][$k]['proxies'])) {
                    $config['proxy-groups'][$k]['proxies'] = [];
                }

                $isFilter = false;
                if (($v['name'] ?? '') !== 'auto-economy') {
                    // 处理正则筛选逻辑
                    $currentProxies = $config['proxy-groups'][$k]['proxies'];
                    $newProxies = [];
                    // 保留非正则项
                    foreach ($currentProxies as $src) {
                        if (!$this->isRegex($src)) {
                            $newProxies[] = $src;
                        } else {
                            // 正则匹配
                            $isFilter = true;
                            foreach ($proxies as $dst) {
                                if ($this->isMatch($src, $dst)) {
                                    $newProxies[] = $dst;
                                }
                            }
                        }
                    }

                    // 如果没有正则过滤，或者过滤后，合并所有新节点
                    if (!$isFilter) {
                        $config['proxy-groups'][$k]['proxies'] = array_merge($proxies, $newProxies);
                    } else {
                        $config['proxy-groups'][$k]['proxies'] = $newProxies;
                    }
                } else {
                    // 自动经济组
                    $config['proxy-groups'][$k]['proxies'] = array_merge($config['proxy-groups'][$k]['proxies'], array_values($proxies_economy));
                }

                // 去重
                $config['proxy-groups'][$k]['proxies'] = array_values(array_unique($config['proxy-groups'][$k]['proxies']));
            }
        }

        // 添加独立的 Info 策略组
        $config['proxy-groups'][] = [
            'name' => 'Info',
            'type' => 'fallback',
            'proxies' => $subsProxies,
            'url' => 'https://www.bing.com',
            'interval' => 43200000
        ];

        // Force the current subscription domain to be a direct rule
        $subsDomain = request()->getHost();
        if (isset($config['rules']) && is_array($config['rules'])) {
            array_unshift($config['rules'], "DOMAIN,{$subsDomain},DIRECT");
        } else {
            $config['rules'] = ["DOMAIN,{$subsDomain},DIRECT"];
        }

        $yaml = Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        $yaml = str_replace('$app_name', $appName, $yaml);
        return response($yaml, 200, [
            'Content-Type' => 'text/yaml',
            'subscription-userinfo' => "upload={$upload}; download={$download}; total={$total}; expire={$expire}",
            'profile-update-interval' => '24',
            'Content-Disposition' => "attachment;filename*=UTF-8''" . rawurlencode($appName),
            'profile-web-page-url' => (string) config('v2board.app_url'),
        ]);
    }

    /** 读取自定义规则，未配置时使用项目自带模板。 */
    protected function template(string $name, bool $legacy = false): string
    {
        $prefix = $legacy ? 'customold' : 'custom';
        $path = resource_path("rules/{$prefix}.{$name}");
        return is_file($path) ? $path : resource_path("rules/default.{$name}");
    }

    /** 按客户端要求附加证书指纹，跳过使用插件的 Shadowsocks。 */
    public static function withCertificateFingerprint(array $proxy, array $server, string $option = 'fingerprint'): array
    {
        $fingerprint = Helper::getTlsCertificateFingerprint($server);
        if ($proxy['type'] !== 'ss' && $fingerprint !== null) {
            $proxy[$option] = $fingerprint;
            $proxy['skip-cert-verify'] = true;
        }
        return $proxy;
    }

    /** 生成 Shadowsocks 节点，兼容 SS 2022、ShadowTLS 和 HTTP 混淆。 */
    public static function buildShadowsocks($password, $server)
    {
        // Standardization v2_server_shadowsocks -> v2node format
        if (isset($server['obfs']) && !empty($server['obfs'])) {
            $server['network'] = $server['obfs'];
            $server['network_settings'] = $server['network_settings'] ?? [];

            if (isset($server['obfs_settings']) && is_array($server['obfs_settings'])) {
                if (!empty($server['obfs_settings']['host'])) {
                    $server['network_settings']['headers']['Host'] = $server['obfs_settings']['host'];
                }
                if (!empty($server['obfs_settings']['path'])) {
                    $server['network_settings']['path'] = $server['obfs_settings']['path'];
                }
            }
        }

        // SS-2022 处理
        if (in_array($server['cipher'], ['2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm'])) {
            $length = ($server['cipher'] === '2022-blake3-aes-128-gcm') ? 16 : 32;
            $serverKey = Helper::getServerKey($server['created_at'], $length);
            $userKey = Helper::uuidToBase64($password, $length);
            $password = "{$serverKey}:{$userKey}";
        }

        // 配置生成
        $array = [
            'name' => $server['name'],
            'type' => 'ss',
            'server' => $server['host'],
            'port' => $server['port'],
            'cipher' => $server['cipher'],
            'password' => $password,
            'udp' => true
        ];

        // 传输层类型 && 传输层参数
        $tlsSettings = $server['tls_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        if ((int)($server['tls'] ?? 0) === 3
            && ($tlsSettings['plugin'] ?? null) === 'shadow-tls'
        ) {
            $shadowTls = trim((string)($tlsSettings['shadow_tls'] ?? ''));
            $shadowTlsFirst = trim(explode(';', $shadowTls)[0] ?? '');
            $shadowTlsSni = trim(explode(':', $shadowTlsFirst)[0] ?? '');
            if ($shadowTlsSni === '') {
                $shadowTlsSni = $server['host'];
            }
            $shadowTlsPassword = $tlsSettings['shadow_tls_password'] ?? null;
            $array['plugin'] = 'shadow-tls';
            $array['client-fingerprint'] = !empty($tlsSettings['fingerprint']) ? $tlsSettings['fingerprint'] : 'chrome';
            $array['plugin-opts'] = [
                'host' => $shadowTlsSni,
                'password' => $shadowTlsPassword,
                'version' => (int)($tlsSettings['shadow_tls_version'] ?? 2),
            ];
        } elseif ($network === 'http') {
            $array['plugin'] = 'obfs';
            $plugin_opts = ['mode' => 'http'];

            $netSettings = $server['network_settings'] ?? [];
            $host = $netSettings['headers']['Host'] ?? $netSettings['Host'] ?? $server['obfs-host'] ?? null;
            $path = $netSettings['path'] ?? $server['obfs-path'] ?? null;

            if ($host) $plugin_opts['host'] = $host;
            if ($path) $plugin_opts['path'] = $path;

            $array['plugin-opts'] = $plugin_opts;
        }

        return $array;
    }

    /** 生成 VMess 节点并兼容旧版传输和 TLS 字段。 */
    public static function buildVmess($uuid, $server)
    {
        // Standardization v2_server_vmess -> v2node format
        if (isset($server['networkSettings'])) {
            $legacy = is_array($server['networkSettings']) ? $server['networkSettings'] : [];
            $current = $server['network_settings'] ?? [];
            $server['network_settings'] = array_replace_recursive($legacy, $current);
            unset($server['networkSettings']);
        }

        // tls 配置只提取 serverName 与 allowInsecure 值
        if (isset($server['tlsSettings'])) {
            $legacy = is_array($server['tlsSettings']) ? $server['tlsSettings'] : [];
            $current = $server['tls_settings'] ?? [];
            if (isset($legacy['serverName'])) $legacy['server_name'] = $legacy['serverName'];
            if (isset($legacy['allowInsecure'])) $legacy['allow_insecure'] = $legacy['allowInsecure'];
            $server['tls_settings'] = array_replace_recursive($legacy, $current);
        }

        // 配置生成
        $array = [
            'name' => $server['name'],
            'type' => 'vmess',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $uuid,
            'alterId' => 0,
            'cipher' => 'auto',
            'udp' => true
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $isTls = !empty($server['tls']);
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($isTls) {
            $array['tls'] = true;
            if ($allowInsecure) {
                $array['skip-cert-verify'] = (bool)$allowInsecure;
            }
            if ($sni) {
                $array['servername'] = $sni;
            }

            if (!empty($tlsSettings['ech'])) {
                if ($tlsSettings['ech'] === 'cloudflare') {
                    $array['ech-opts'] = [
                        'enable' => true,
                        'query-server-name' => 'cloudflare-ech.com'
                    ];
                } elseif ($tlsSettings['ech'] === 'custom' && !empty($tlsSettings['ech_config'])) {
                    $array['ech-opts'] = [
                        'enable' => true,
                        'config' => is_array($tlsSettings['ech_config']) ? $tlsSettings['ech_config'] : [$tlsSettings['ech_config']]
                    ];
                }
            }
        }

        // 传输层类型 & 传输层参数 (Host/Path)
        if ($network === 'tcp') {
            $array['network'] = 'tcp';
            if (($netSettings['header']['type'] ?? '') == 'http') {
                $array['network'] = 'http';
                $headers = $netSettings['header']['request']['headers'] ?? [];
                $paths = $netSettings['header']['request']['path'] ?? [];

                if (!empty($headers['Host'][0])) $array['http-opts']['headers']['Host'] = $headers['Host'];
                if (!empty($paths[0])) $array['http-opts']['path'] = $paths;
            }
        } elseif ($network === 'ws') {
            $array['network'] = 'ws';
            $array['ws-opts'] = [];

            if (!empty($netSettings['path'])) {
                $array['ws-opts']['path'] = $netSettings['path'];
            }
            if (!empty($netSettings['headers']['Host'])) {
                $array['ws-opts']['headers'] = ['Host' => $netSettings['headers']['Host']];
            }
            if (isset($netSettings['security'])) {
                $array['cipher'] = $netSettings['security'];
            }
        } elseif ($network === 'httpupgrade') {
            $netSettings['headers']['Host'] ??= $netSettings['host'] ?? null;
            $array['network'] = 'ws';
            $array['ws-opts'] = [];
            $array['ws-opts']['v2ray-http-upgrade'] = true;
            $array['ws-opts']['v2ray-http-upgrade-fast-open'] = true;

            if (!empty($netSettings['path'])) {
                $array['ws-opts']['path'] = $netSettings['path'];
            }
            if (!empty($netSettings['headers']['Host'])) {
                $array['ws-opts']['headers'] = ['Host' => $netSettings['headers']['Host']];
            }
        } elseif ($network === 'grpc') {
            $array['network'] = 'grpc';
            $array['grpc-opts'] = [];
            if (!empty($netSettings['serviceName'])) {
                $array['grpc-opts']['grpc-service-name'] = $netSettings['serviceName'];
            }
        }

        return self::withCertificateFingerprint($array, $server);
    }

    /** 生成 VLESS 节点及其 Reality 和加密参数。 */
    public static function buildVless($uuid, $server)
    {
        // 配置生成
        $array = [
            'name' => $server['name'],
            'type' => 'vless',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $uuid,
            'udp' => true
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $isTls = !empty($server['tls']);
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($isTls) {
            $array['tls'] = true;
            $array['client-fingerprint'] = !empty($tlsSettings['fingerprint']) ? $tlsSettings['fingerprint'] : 'chrome';

            if ($allowInsecure) {
                $array['skip-cert-verify'] = (bool)$allowInsecure;
            }
            if ($sni) {
                $array['servername'] = $sni;
            }

            if (!empty($tlsSettings['ech'])) {
                if ($tlsSettings['ech'] === 'cloudflare') {
                    $array['ech-opts'] = [
                        'enable' => true,
                        'query-server-name' => 'cloudflare-ech.com'
                    ];
                } elseif ($tlsSettings['ech'] === 'custom' && !empty($tlsSettings['ech_config'])) {
                    $array['ech-opts'] = [
                        'enable' => true,
                        'config' => is_array($tlsSettings['ech_config']) ? $tlsSettings['ech_config'] : [$tlsSettings['ech_config']]
                    ];
                }
            }

            if (!empty($server['flow'])) {
                $array['flow'] = $server['flow'];
            }

            // REALITY
            if ($server['tls'] == 2) {
                $array['reality-opts'] = [
                    'public-key' => $tlsSettings['public_key'] ?? '',
                    'short-id' => $tlsSettings['short_id'] ?? '',
                    'support-x25519mlkem768' => true
                ];
            }
        }

        // 传输层类型 && 传输层参数 (Host/Path)
        if ($network === 'tcp') {
            $array['network'] = 'tcp';
            if (($netSettings['header']['type'] ?? '') == 'http') {
                $array['network'] = 'http';
                $headers = $netSettings['header']['request']['headers'] ?? [];
                $paths = $netSettings['header']['request']['path'] ?? [];

                if (!empty($headers['Host'][0])) $array['http-opts']['headers']['Host'] = $headers['Host'];
                if (!empty($paths[0])) $array['http-opts']['path'] = $paths;
            }
        } elseif ($network === 'ws') {
            $array['network'] = 'ws';
            $array['ws-opts'] = [];

            if (!empty($netSettings['path'])) {
                $array['ws-opts']['path'] = $netSettings['path'];
            }
            if (!empty($netSettings['headers']['Host'])) {
                $array['ws-opts']['headers'] = ['Host' => $netSettings['headers']['Host']];
            }
        } elseif ($network === 'httpupgrade') {
            $netSettings['headers']['Host'] ??= $netSettings['host'] ?? null;
            $array['network'] = 'ws';
            $array['ws-opts'] = [];
            $array['ws-opts']['v2ray-http-upgrade'] = true;
            $array['ws-opts']['v2ray-http-upgrade-fast-open'] = true;

            if (!empty($netSettings['path'])) {
                $array['ws-opts']['path'] = $netSettings['path'];
            }
            if (!empty($netSettings['headers']['Host'])) {
                $array['ws-opts']['headers'] = ['Host' => $netSettings['headers']['Host']];
            }
        } elseif ($network === 'grpc') {
            $array['network'] = 'grpc';
            $array['grpc-opts'] = [];
            if (!empty($netSettings['serviceName'])) {
                $array['grpc-opts']['grpc-service-name'] = $netSettings['serviceName'];
            }
        }

        // VLESS encryption
        if (!empty($server['encryption']) && !empty($server['encryption_settings'])) {
            $encryptionSettings = $server['encryption_settings'];
            $encStr = $server['encryption'] ?? 'mlkem768x25519plus';
            $encStr .= '.' . ($encryptionSettings['mode'] ?? 'native');
            $encStr .= '.' . ($encryptionSettings['rtt'] ?? '1rtt');
            if (!empty($encryptionSettings['client_padding'])) {
                $encStr .= '.' . $encryptionSettings['client_padding'];
            }
            $encStr .= '.' . ($encryptionSettings['password'] ?? '');

            $array['encryption'] = $encStr;
        }

        return self::withCertificateFingerprint($array, $server);
    }

    /** 生成 Trojan 节点及其传输和 TLS 参数。 */
    public static function buildTrojan($password, $server)
    {
        // Standardization v2_server_trojan -> v2node format
        $server['tls_settings'] = $server['tls_settings'] ?? [];

        // v2_server_trojan 表：将外层列字段映射到 tls_settings
        if (isset($server['allow_insecure'])) {
            $server['tls_settings']['allow_insecure'] = (bool)$server['allow_insecure'];
        }
        if (isset($server['server_name'])) {
            $server['tls_settings']['server_name'] = $server['server_name'];
        }
        unset($server['allow_insecure']);
        unset($server['server_name']);

        // 配置生成
        $array = [
            'name' => $server['name'],
            'type' => 'trojan',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'udp' => true
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        // 传输层类型 && 传输层参数
        if ($network === 'grpc') {
            $array['network'] = 'grpc';
            if (!empty($netSettings['serviceName'])) {
                $array['grpc-opts']['grpc-service-name'] = $netSettings['serviceName'];
            }
        } elseif ($network === 'ws') {
            $array['network'] = 'ws';
            if (!empty($netSettings['path'])) {
                $array['ws-opts']['path'] = $netSettings['path'];
            }
            if (!empty($netSettings['headers']['Host'])) {
                $array['ws-opts']['headers']['Host'] = $netSettings['headers']['Host'];
            }
        }

        if ($sni) {
            $array['sni'] = $sni;
        }
        if ($allowInsecure) {
            $array['skip-cert-verify'] = (bool)$allowInsecure;
        }

        if (!empty($tlsSettings['ech'])) {
            if ($tlsSettings['ech'] === 'cloudflare') {
                $array['ech-opts'] = [
                    'enable' => true,
                    'query-server-name' => 'cloudflare-ech.com'
                ];
            } elseif ($tlsSettings['ech'] === 'custom' && !empty($tlsSettings['ech_config'])) {
                $array['ech-opts'] = [
                    'enable' => true,
                    'config' => is_array($tlsSettings['ech_config']) ? $tlsSettings['ech_config'] : [$tlsSettings['ech_config']]
                ];
            }
        }

        return self::withCertificateFingerprint($array, $server);
    }

    /** 生成 TUIC 节点并保留端口跳跃范围。 */
    public static function buildTuic($password, $server)
    {
        // Standardization v2_server_tuic -> v2node format
        $server['tls_settings'] = $server['tls_settings'] ?? [];
        // v2_server_tuic 表：将外层列字段映射到 tls_settings
        if (isset($server['insecure'])) {
            $server['tls_settings']['allow_insecure'] = (bool)$server['insecure'];
        }
        if (isset($server['server_name'])) {
            $server['tls_settings']['server_name'] = $server['server_name'];
        }
        unset($server['insecure']);
        unset($server['server_name']);

        // 端口跳跃逻辑
        // 端口跳跃原始值示例："1234,5000-6000,7044,8000-9000"
        // ClashMeta 支持的端口段示例："5000-6000/8000-9000,1234,7044" 支持直接填原始值
        $rawPort = (string)($server['mport'] ?? $server['port']);
        $primaryPort = $rawPort;
        $hasPorts = false;

        if (strpos($rawPort, ',') !== false) {
            $hasPorts = true;
            $parts = explode(',', $rawPort);
            $firstPart = $parts[0];
            if (strpos($firstPart, '-') !== false) {
                $range = explode('-', $firstPart);
                $primaryPort = $range[0];
            } else {
                $primaryPort = $firstPart;
            }
        } elseif (strpos($rawPort, '-') !== false) {
            $hasPorts = true;
            $range = explode('-', $rawPort);
            $primaryPort = $range[0];
        }

        $array = [
            'name' => $server['name'],
            'type' => 'tuic',
            'server' => $server['host'],
            'port' => (int)$primaryPort,
            'uuid' => $password,
            'password' => $password,
            'alpn' => ['h3'],
            'reduce-rtt' => !empty($server['zero_rtt_handshake']),
            'udp-relay-mode' => $server['udp_relay_mode'] ?? 'native',
            'congestion-controller' => $server['congestion_control'] ?? 'cubic',
        ];

        if ($hasPorts) {
            $array['ports'] = $rawPort;
        }

        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        // disable_sni 处理
        if (isset($server['disable_sni']) && $server['disable_sni'] == 1) {
            $array['disable-sni'] = true;
        } elseif (!empty($sni)) {
            $array['sni'] = $sni;
        }

        if ($allowInsecure) {
            $array['skip-cert-verify'] = (bool)$allowInsecure;
        }

        return self::withCertificateFingerprint($array, $server);
    }

    /** 生成 AnyTLS 节点及其 TLS 参数。 */
    public static function buildAnyTLS($password, $server)
    {
        // Standardization v2_server_anytls -> v2node format
        $server['tls_settings'] = $server['tls_settings'] ?? [];

        // v2_server_anytls 表：将外层列字段映射到 tls_settings
        if (isset($server['insecure'])) {
            $server['tls_settings']['allow_insecure'] = (bool)$server['insecure'];
        }
        if (isset($server['server_name'])) {
            $server['tls_settings']['server_name'] = $server['server_name'];
        }
        unset($server['insecure']);
        unset($server['server_name']);

        $array = [
            'name' => $server['name'],
            'type' => 'anytls',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'client-fingerprint' => 'chrome',
            'udp' => true,
            'alpn' => [
                'h2',
                'http/1.1',
            ],
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($sni) {
            $array['sni'] = $sni;
        }
        if ($allowInsecure) {
            $array['skip-cert-verify'] = (bool)$allowInsecure;
        }

        return self::withCertificateFingerprint($array, $server);
    }

    /** 生成 Hysteria 2 节点及其端口跳跃和混淆配置。 */
    public static function buildHysteria2($password, $server)
    {
        // Standardization v2_server_hysteria -> v2node format
        $server['tls_settings'] = $server['tls_settings'] ?? [];
        if (isset($server['insecure'])) {
            $server['tls_settings']['allow_insecure'] = (bool)$server['insecure'];
        }
        if (isset($server['server_name'])) {
            $server['tls_settings']['server_name'] = $server['server_name'];
        }
        unset($server['insecure']);
        unset($server['server_name']);

        // 端口跳跃逻辑
        // 端口跳跃原始值示例："1234,5000-6000,7044,8000-9000"
        // ClashMeta 支持的端口段示例："5000-6000/8000-9000,1234,7044" 支持直接填原始值
        $rawPort = (string)($server['mport'] ?? $server['port']);
        $primaryPort = $rawPort;
        $hasPorts = false;

        if (strpos($rawPort, ',') !== false) {
            $hasPorts = true;
            $parts = explode(',', $rawPort);
            $firstPart = $parts[0];
            if (strpos($firstPart, '-') !== false) {
                $range = explode('-', $firstPart);
                $primaryPort = $range[0];
            } else {
                $primaryPort = $firstPart;
            }
        } elseif (strpos($rawPort, '-') !== false) {
            $hasPorts = true;
            $range = explode('-', $rawPort);
            $primaryPort = $range[0];
        }

        // 配置生成
        $array = [
            'name' => $server['name'],
            'type' => 'hysteria2',
            'server' => $server['host'],
            'port' => (int)$primaryPort,
            'password' => $password,
            'udp' => true
        ];

        if ($hasPorts) {
            $array['ports'] = $rawPort;
            // $array['mport'] = $rawPort; 过时参数
        }

        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($sni) {
            $array['sni'] = $sni;
        }
        if ($allowInsecure) {
            $array['skip-cert-verify'] = (bool)$allowInsecure;
        }

        if (isset($server['obfs_password']) && !empty($server['obfs_password'])) {
            $array['obfs'] = $server['obfs'] ?? 'salamander';
            $array['obfs-password'] = $server['obfs_password'];
        }

        return self::withCertificateFingerprint($array, $server);
    }

    /** 使用本地占位节点向旧客户端显示升级提示。 */
    private function handleOldClient()
    {
        $config = Yaml::parseFile($this->template('clash.yaml', true));

        $messages = [
            'Clash 版本太低已失效',
            '请在网站使用文档处下载最新版本',
            '清除旧版本数据重新导入订阅方可使用',
            '请今后务必保持使用最新版本客户端',
            '不要再等不能用了再更新',
            "新版会带来新特性支持",
            "并解决潜在的安全问题",
            "代理工具，保持更新是很有必要的",
            "不懂请卸载本软件重装不保留数据"
        ];

        $proxy = [];
        $proxies = [];

        foreach ($messages as $msg) {
            $proxy[] = [
                "name" => $msg,
                "type" => "vmess",
                "server" => "127.0.0.1",
                "port" => 1,
                "uuid" => '00000000-0000-0000-0000-000000000000',
                "alterId" => 0,
                "cipher" => "auto"
            ];
            $proxies[] = $msg;
        }

        $config['proxies'] = array_merge($config['proxies'] ?? [], $proxy);
        foreach ($config['proxy-groups'] ?? [] as $k => $v) {
            $config['proxy-groups'][$k]['proxies'] = array_merge($proxies, $config['proxy-groups'][$k]['proxies'] ?? []);
        }

        // Force the current subscription domain to be a direct rule
        $subsDomain = request()->getHost();
        if (isset($config['rules']) && is_array($config['rules'])) {
            array_unshift($config['rules'], "DOMAIN,{$subsDomain},DIRECT");
        } else {
            $config['rules'] = ["DOMAIN,{$subsDomain},DIRECT"];
        }

        $yaml = Yaml::dump($config);
        $appName = config('v2board.app_name', 'V2Board');
        $yaml = str_replace('$app_name', $appName, $yaml);

        return response($yaml, 200, ['Content-Type' => 'text/yaml']);
    }

    /** 判断策略组条目是否为有效的正则表达式。 */
    private function isRegex($exp)
    {
        return @preg_match($exp, '') !== false;
    }

    /** 判断节点名称是否符合策略组的筛选条件。 */
    private function isMatch($exp, $str)
    {
        return @preg_match($exp, $str);
    }
}

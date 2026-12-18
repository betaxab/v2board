<?php

namespace App\Protocols;

use App\Utils\Helper;

class Surge
{
    public $flag = 'surge';
    private $servers;
    private $user;
    private $emoji;

    /** 保存订阅用户、节点列表和客户端选项。 */
    public function __construct($user, $servers, $emoji = false)
    {
        $this->user = $user;
        $this->servers = $servers;
        $this->emoji = $emoji;
    }

    /** 按客户端要求生成订阅内容。 */
    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;

        $emoji = (bool) $this->emoji;

        $userAgent = request()->userAgent() ?? '';

        // 版本检查
        if (preg_match('/Surge\s+(iOS|Mac)(?:\/([\d.]+))?/', $userAgent, $matches)) {
            $uaPlatform = $matches[1];
            $uaVersion = isset($matches[2]) ? (float)$matches[2] : null; // 获取版本号（浮点数）

            if (!empty($uaVersion) && !empty($uaPlatform)) {
                // Surge mac 小于 3122 (5.9.0) 或者 Surge iOS 小于 3430 (5.14.3)
                $appVer = ($uaPlatform === 'iOS') ? 3430 : 3122;
                if ($uaVersion < $appVer) {
                    return $this->handleOldClient($user, $emoji);
                }
            }
        }

        $appName = config('v2board.app_name', 'V2Board');

        $proxies = '';
        $proxyGroup = '';
        $uuid = $user['uuid'] ?? '';

        foreach ($servers as $item) {
            // 处理 v2node 协议
            if (($item['type'] ?? null) === 'v2node' && isset($item['protocol'])) {
                $item['type'] = $item['protocol'];
            }

            // Emoji 处理
            $item['name'] = $emoji ? Helper::addEmoji($item['name']) : $item['name'];

            // 提前过滤不支持的传输协议 (Surge 不支持 gRPC, HTTPUpgrade, mKCP, XHTTP)
            $network = $item['network'] ?? 'tcp';
            if (in_array($network, ['grpc', 'httpupgrade', 'kcp', 'xhttp'])) {
                continue;
            }

            $proxyConfig = '';
            switch ($item['type']) {
                case 'shadowsocks':
                    $proxyConfig = self::buildShadowsocks($uuid, $item);
                    break;
                case 'vmess':
                    $proxyConfig = self::buildVmess($uuid, $item);
                    break;
                case 'vless':
                    $proxyConfig = self::buildVless($uuid, $item);
                    break;
                case 'trojan':
                    $proxyConfig = self::buildTrojan($uuid, $item);
                    break;
                case 'tuic':
                    $proxyConfig = self::buildTuic($uuid, $item);
                    break;
                case 'anytls':
                    $proxyConfig = self::buildAnyTLS($uuid, $item);
                    break;
                case 'hysteria':
                    // Surge 只支持 HY2
                    if ((int) ($item['version'] ?? 1) !== 2) {
                        continue 2;
                    }
                    $proxyConfig = self::buildHysteria2($uuid, $item);
                    break;
                case 'hysteria2':
                    $proxyConfig = self::buildHysteria2($uuid, $item);
                    break;
            }

            if (!empty($proxyConfig)) {
                $proxies .= $proxyConfig;
                $proxyGroup .= $item['name'] . ', ';
            }
        }

        // 处理自动策略组 (去除包含 X 倍率的节点)
        $proxyAutoEconomyArr = array_map('trim', explode(',', $proxyGroup));
        $proxyAutoEconomyArr = array_filter($proxyAutoEconomyArr, function ($v) {
            return !empty($v) && !preg_match('/\([1-9].*X\)/', $v);
        });
        $proxyAutoEconomy = implode(', ', $proxyAutoEconomyArr);

        // 读取模板
        $defaultConfig = base_path() . '/resources/rules/default.surge.conf';
        $customConfig = base_path() . '/resources/rules/custom.surge.conf';
        $configContent = '';

        if (\File::exists($customConfig)) {
            $configContent = file_get_contents($customConfig);
        } elseif (file_exists($defaultConfig)) {
            $configContent = file_get_contents($defaultConfig);
        }

        // Subscription link
        $emoji = $emoji ? '1' : '0';
        $subsURL = Helper::getSubscribeUrl($user['token']) . "&emoji={$emoji}";
        $subsDomain = request()->getHost();

        $configContent = str_replace('$subs_link', $subsURL, $configContent);
        $configContent = str_replace('$subs_domain', $subsDomain, $configContent);
        $configContent = str_replace('$proxies', $proxies, $configContent);
        $configContent = str_replace('$proxy_group', rtrim($proxyGroup, ', '), $configContent);
        $configContent = str_replace('$proxy_auto_economy', $proxyAutoEconomy, $configContent);

        // 订阅信息头
        $upload = round(($user['u'] ?? 0) / (1024*1024*1024), 2);
        $download = round(($user['d'] ?? 0) / (1024*1024*1024), 2);
        $totalTraffic = round(($user['transfer_enable'] ?? 0) / (1024*1024*1024), 2);
        $remainingTraffic = round((($user['transfer_enable'] ?? 0) - ($user['u'] ?? 0) - ($user['d'] ?? 0)) / (1024*1024*1024), 2);
        $expireDate = empty($user['expired_at']) ? '长期有效' : date('Y-m-d', $user['expired_at']);
        $subscribeInfo = "title=订阅信息, content=Upload: {$upload}GB\\nDownload: {$download}GB\\nRemaining: {$remainingTraffic}GB\\nTotal: {$totalTraffic}GB\\nExpire: {$expireDate}";

        $configContent = str_replace('$subscribe_info', $subscribeInfo, $configContent);

        return response($configContent)->header('Content-Disposition',
            "attachment;filename*=UTF-8''" . rawurlencode($appName) . '.conf'
        );
    }

    /** 生成仅含升级提示的旧版客户端订阅。 */
    private static function handleOldClient($user, $emoji)
    {
        $messages = [
            "Surge 已过期失效",
            "请在 App Store 中更新至最新版本",
            "更新完毕后需手动更新订阅方可使用",
            "请今后务必保持使用最新版本客户端",
            "不要再等不能用了再更新",
            "新版会带来新特性支持",
            "并解决潜在的安全问题",
            "代理工具，保持更新是很有必要的"
        ];

        $proxies = '';
        $proxyGroup = '';

        foreach ($messages as $msg) {
            $proxies .= "{$msg}=vmess, demo.com, 1, username=00000000-0000-0000-0000-000000000000, vmess-aead=true\r\n";
            $proxyGroup .= "{$msg}, ";
        }

        $customConfig = base_path() . '/resources/rules/customold.surge.conf';
        $defaultConfig = resource_path('rules/default.surge.conf');
        $config = file_get_contents(is_file($customConfig) ? $customConfig : $defaultConfig);

        // Subscription link
        $emoji = $emoji ? '1' : '0';
        $subsURL = Helper::getSubscribeUrl($user['token']) . "&emoji={$emoji}";
        $subsDomain = request()->getHost();

        $config = str_replace('$subs_link', $subsURL, $config);
        $config = str_replace('$subs_domain', $subsDomain, $config);
        $config = str_replace('$proxies', $proxies, $config);
        $config = str_replace('$proxy_group', rtrim($proxyGroup, ', '), $config);
        $config = str_replace('$proxy_auto_economy', rtrim($proxyGroup, ', '), $config);
        $config = str_replace('$subscribe_info', "title=订阅信息, content={$messages[0]}", $config);
        return $config;
    }

    /** 生成 Shadowsocks 节点及其插件配置。 */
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

        // SS2022 处理
        if (in_array($server['cipher'], ['2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm'])) {
            $length = ($server['cipher'] === '2022-blake3-aes-128-gcm') ? 16 : 32;
            $serverKey = Helper::getServerKey($server['created_at'], $length);
            $userKey = Helper::uuidToBase64($password, $length);
            $password = "{$serverKey}:{$userKey}";
        }

        // 配置生成
        $config = [
            "{$server['name']}=ss",
            "{$server['host']}",
            "{$server['port']}",
            "encrypt-method={$server['cipher']}",
            "password={$password}"
        ];

        // 传输层
        $network = $server['network'] ?? 'tcp';
        $tlsSettings = $server['tls_settings'] ?? [];

        $shadowTlsEnabled = (int)($server['tls'] ?? 0) === 3 && ($tlsSettings['plugin'] ?? null) === 'shadow-tls';
        if ($network === 'http' && !$shadowTlsEnabled) {
            $config[] = 'obfs=http';

            $netSettings = $server['network_settings'] ?? [];
            $host = $netSettings['headers']['Host'] ?? $netSettings['Host'] ?? $server['obfs-host'] ?? null;
            $path = $netSettings['path'] ?? null;

            if ($host) $config[] = "obfs-host={$host}";
            if ($path) $config[] = "obfs-uri={$path}";
        }

        if ($shadowTlsEnabled) {
            $shadowTls = trim((string)($tlsSettings['shadow_tls'] ?? ''));
            $shadowTlsFirst = trim(explode(';', $shadowTls)[0] ?? '');
            $shadowTlsSni = trim(explode(':', $shadowTlsFirst)[0] ?? '');
            if ($shadowTlsSni === '') {
                $shadowTlsSni = $server['host'];
            }
            $config[] = "shadow-tls-sni={$shadowTlsSni}";
            $config[] = 'shadow-tls-password=' . ($tlsSettings['shadow_tls_password'] ?? '');
            $config[] = 'shadow-tls-version=' . ($tlsSettings['shadow_tls_version'] ?? 2);
        }

        $config[] = 'tfo=false';
        $config[] = 'udp-relay=true';

        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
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
            unset($server['tlsSettings']);
        }

        // 配置生成
        $config = [
            "{$server['name']}=vmess",
            "{$server['host']}",
            "{$server['port']}",
            "username={$uuid}",
            'vmess-aead=true',
            'tfo=false',
            'udp-relay=true'
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $isTls = !empty($server['tls']);
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($isTls) {
            Helper::appendTlsCertificateFingerprint($config, $server, 'server-cert-fingerprint-sha256');
            $config[] = 'tls=true';
            if ($allowInsecure) {
                $config[] = 'skip-cert-verify=true';
            }
            if ($sni) {
                $config[] = "sni={$sni}";
            }
        }

        if ($network === 'tcp' && ($netSettings['header']['type'] ?? '') === 'http') {
            return '';
        }

        $security = $netSettings['security'] ?? 'auto';
        if ($security === 'aes-128-gcm') {
            $config[] = 'encrypt-method=aes-128-gcm';
        } elseif (in_array($security, ['chacha20-poly1305', 'chacha20-ietf-poly1305'], true)) {
            $config[] = 'encrypt-method=chacha20-ietf-poly1305';
        }

        if ($network === 'ws') {
            $config[] = 'ws=true';
            $host = Helper::getWebSocketHost($netSettings);
            $path = $netSettings['path'] ?? null;

            if ($host) $config[] = "ws-headers=Host:{$host}";
            if ($path) $config[] = "ws-path={$path}";
        }

        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    /** 生成 VLESS 节点及其传输和 Reality 参数。 */
    public static function buildVless($uuid, $server)
    {
        // 配置生成
        $config = [
            "{$server['name']}=vless",
            "{$server['host']}",
            "{$server['port']}",
            "username={$uuid}",
            'tfo=true',
            'udp-relay=true'
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $isTls = !empty($server['tls']);
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($isTls) {
            Helper::appendTlsCertificateFingerprint($config, $server, 'server-cert-fingerprint-sha256');
            $config[] = 'tls=true';
            if ($allowInsecure) {
                $config[] = 'skip-cert-verify=true';
            }
            if ($sni) {
                $config[] = "sni={$sni}";
            }
            // REALITY
            if ($server['tls'] == 2) {
                if (isset($tlsSettings['public_key'])) $config[] = "reality-public-key={$tlsSettings['public_key']}";
                if (isset($tlsSettings['short_id'])) $config[] = "reality-short-id={$tlsSettings['short_id']}";
            }
        } else {
            $config[] = 'tls=false';
        }

        // VLESS 加密与传输层 TLS 独立，启用加密时也可以使用 Vision。
        $encrypted = !empty($server['encryption']) && $server['encryption'] !== 'none';
        if (($isTls || $encrypted) && !empty($server['flow'])) {
            $config[] = "flow={$server['flow']}";
        }
        if ($encrypted) {
            $settings = $server['encryption_settings'] ?? [];
            if (empty($settings['password'])) {
                return '';
            }
            $parts = [$server['encryption'], $settings['mode'] ?? 'native', $settings['rtt'] ?? '1rtt'];
            if (!empty($settings['client_padding'])) {
                $parts[] = $settings['client_padding'];
            }
            $parts[] = $settings['password'];
            $config[] = 'encryption=' . implode('.', $parts);
        }

        // 传输层类型
        if ($network === 'ws') {
            $config[] = 'ws=true';
        } elseif ($network === 'tcp') {
            // Surge 不支持 VLess + HTTP，需要剔除掉
            $header = $netSettings['header'] ?? [];
            if (($header['type'] ?? '') === 'http') {
                return '';
            }
        } elseif ($network === 'grpc') {
            $config[] = 'grpc=true';
            if (!empty($netSettings['serviceName'])) {
                $config[] = "grpc-service-name={$netSettings['serviceName']}";
            }
            if (!empty($netSettings['authority'])) {
                $config[] = "grpc-authority={$netSettings['authority']}";
            }
            if (($netSettings['multiMode'] ?? false) || (($netSettings['mode'] ?? '') === 'multi')) {
                $config[] = 'grpc-mode=multi';
            }
        }

        // 传输层参数 (Host/Path)
        $host = null;
        $path = null;

        if ($network === 'tcp') {
            $header = $netSettings['header'] ?? [];
            if (($header['type'] ?? '') === 'http') {
                $host = $header['request']['headers']['Host'][0] ?? null;
                $path = $header['request']['path'][0] ?? null;
            }
        } elseif ($network === 'ws') {
            $host = Helper::getWebSocketHost($netSettings);
            $path = $netSettings['path'] ?? null;
        }

        if ($host) $config[] = "ws-headers=Host:{$host}";
        if ($path) $config[] = "ws-path={$path}";

        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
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
        $config = [
            "{$server['name']}=trojan",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
            'tfo=false',
            'udp-relay=true'
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        // 传输层类型
        if ($network === 'ws') {
            $config[] = 'ws=true';
        }

        // 传输层参数 (Host/Path)
        if ($network === 'ws') {
            $host = Helper::getWebSocketHost($netSettings);
            $path = $netSettings['path'] ?? null;

            if ($host) $config[] = "ws-headers=Host:{$host}";
            if ($path) $config[] = "ws-path={$path}";
        }

        if ($sni) {
            $config[] = "sni={$sni}";
        }
        if ($allowInsecure) {
            $config[] = 'skip-cert-verify=true';
        }

        $config = array_filter($config);
        Helper::appendTlsCertificateFingerprint($config, $server, 'server-cert-fingerprint-sha256');
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    // 参考文档: https://manual.nssurge.com/policy/proxy.html
    /** 生成 Hysteria 2 节点及其端口与混淆配置。 */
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
        // Surge 支持的端口段示例：port-hopping="1234;5000-6000;7044;8000-9000"
        $rawPort = (string)($server['mport'] ?? $server['port']);
        $portHopping = null;
        $primaryPort = $rawPort;

        // 处理 "1234,5000-6000" 这种格式
        if (strpos($rawPort, ',') !== false) {
            $portHopping = str_replace(',', ';', $rawPort);
            $ports = explode(',', $rawPort);
            $primaryPort = $ports[0];

            // 如果第一个是范围，取起始端口作为主端口
            if (strpos($primaryPort, '-') !== false) {
                $range = explode('-', $primaryPort);
                $primaryPort = $range[0];
            }
        } elseif (strpos($rawPort, '-') !== false) {
             $portHopping = $rawPort;
             $range = explode('-', $rawPort);
             $primaryPort = $range[0];
        }

        // 配置生成
        $config = [
            "{$server['name']}=hysteria2",
            "{$server['host']}",
            "{$primaryPort}",
            "password={$password}"
        ];

        if (!empty($server['up_mbps'])) {
            $config[] = "download-bandwidth={$server['up_mbps']}";
        }
        $config[] = 'udp-relay=true';

        if ($portHopping) {
            $config[] = "port-hopping=\"{$portHopping}\"";
            $config[] = 'port-hopping-interval=30';
        }

        if (isset($server['obfs_password']) && !empty($server['obfs_password'])) {
            $config[] = "salamander-password={$server['obfs_password']}";
        }

        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($sni) {
            $config[] = "sni={$sni}";
        }
        if ($allowInsecure) {
            $config[] = 'skip-cert-verify=true';
        }

        $config = array_filter($config);
        Helper::appendTlsCertificateFingerprint($config, $server, 'server-cert-fingerprint-sha256');
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    // 参考文档: https://manual.nssurge.com/policy/proxy.html
    /** 生成 TUIC 节点及其连接参数。 */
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
        // Surge 支持的端口段示例：port-hopping="1234;5000-6000;7044;8000-9000"
        $rawPort = (string)($server['mport'] ?? $server['port']);
        $portHopping = null;
        $primaryPort = $rawPort;

        // 处理 "1234,5000-6000" 这种格式
        if (strpos($rawPort, ',') !== false) {
            $portHopping = str_replace(',', ';', $rawPort);
            $ports = explode(',', $rawPort);
            $primaryPort = $ports[0];

            // 如果第一个是范围，取起始端口作为主端口
            if (strpos($primaryPort, '-') !== false) {
                $range = explode('-', $primaryPort);
                $primaryPort = $range[0];
            }
        } elseif (strpos($rawPort, '-') !== false) {
             $portHopping = $rawPort;
             $range = explode('-', $rawPort);
             $primaryPort = $range[0];
        }

        // 配置生成
        $config = [
            "{$server['name']}=tuic-v5",
            "{$server['host']}",
            "{$primaryPort}",
            "uuid={$password}",
            "password={$password}",
            'alpn=h3',
            'version=5',
            // 'tfo=false',
            'udp-relay=true'
        ];

        if ($portHopping) {
            $config[] = "port-hopping=\"{$portHopping}\"";
            $config[] = 'port-hopping-interval=30';
        }

        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        // 当禁用 SNI 时需要 sni=off
        if (isset($server['disable_sni']) && $server['disable_sni'] == 1) {
             $config[] = 'sni=off';
        } elseif ($sni) {
             $config[] = "sni={$sni}";
        }

        if ($allowInsecure) {
            $config[] = 'skip-cert-verify=true';
        }

        $config = array_filter($config);
        Helper::appendTlsCertificateFingerprint($config, $server, 'server-cert-fingerprint-sha256');
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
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

        // 配置生成
        $config = [
            "{$server['name']}=anytls",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
            'tfo=false',
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($sni) {
            $config[] = "sni={$sni}";
        }
        if ($allowInsecure) {
            $config[] = 'skip-cert-verify=true';
        }

        Helper::appendTlsCertificateFingerprint($config, $server, 'server-cert-fingerprint-sha256');
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }
}

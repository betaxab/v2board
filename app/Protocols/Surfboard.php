<?php

namespace App\Protocols;

use App\Utils\Helper;

class Surfboard
{
    public $flag = 'surfboard';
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

        $uaKeywords = 'surfboard\ profile\ fetcher';

        $userAgent = request()->userAgent() ?? '';

        if (preg_match("/$uaKeywords/i", $userAgent)) {
            return $this->handleOldClient($user, $emoji);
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

            // 提前过滤不支持的传输协议 (Surfboard 不支持 gRPC, HTTPUpgrade, mKCP, XHTTP)
            $network = $item['network'] ?? 'tcp';
            if (in_array($network, ['grpc', 'httpupgrade', 'kcp', 'xhttp'])) {
                continue;
            }

            $proxyConfig = '';
            switch ($item['type']) {
                case 'shadowsocks':
                    if ((int) ($item['tls'] ?? 0) === 3 && ($item['tls_settings']['plugin'] ?? null) === 'shadow-tls') {
                        continue 2;
                    }
                    if (in_array($item['cipher'], ['aes-128-gcm', 'aes-192-gcm','aes-256-gcm','chacha20-ietf-poly1305'])) {
                        $proxyConfig = self::buildShadowsocks($uuid, $item);
                    }
                    break;
                case 'vmess':
                    $proxyConfig = self::buildVmess($uuid, $item);
                    break;
                case 'anytls':
                    $proxyConfig = self::buildAnyTLS($uuid, $item);
                    break;
                case 'trojan':
                    $proxyConfig = self::buildTrojan($uuid, $item);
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
        $defaultConfig = base_path() . '/resources/rules/default.surfboard.conf';
        $customConfig = base_path() . '/resources/rules/custom.surfboard.conf';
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
            "Surfboard太旧已终止支持",
            "登官网wangzhi.upear.org",
            "登录后使用文档处可下最新版本",
            "Android用ClashMetaforAndroid",
            "或者FLClash",
            "请今后务必保持使用最新版本客户端",
            "不要再等不能用了再更新",
            "当前客户端请直接卸载不留数据",
        ];

        $proxies = '';
        $proxyGroup = '';

        foreach ($messages as $msg) {
            $proxies .= "{$msg}=vmess, demo.com, 1, username=00000000-0000-0000-0000-000000000000, vmess-aead=true\r\n";
            $proxyGroup .= "{$msg}, ";
        }

        $customConfig = base_path() . '/resources/rules/customold.surfboard.conf';
        $defaultConfig = resource_path('rules/default.surfboard.conf');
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

        if ($network === 'http') {
            $config[] = 'obfs=http';

            $netSettings = $server['network_settings'] ?? [];
            $host = $netSettings['headers']['Host'] ?? $netSettings['Host'] ?? $server['obfs-host'] ?? null;
            $path = $netSettings['path'] ?? null;

            if ($host) $config[] = "obfs-host={$host}";
            if ($path) $config[] = "obfs-uri={$path}";
        }

        $config[] = 'tfo=true';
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

    /** 生成 AnyTLS 节点及其 TLS 参数。 */
    public static function buildAnyTLS($password, $server)
    {
        $tlsSettings = $server['tls_settings'] ?? [];
        $allowInsecure = ($server['insecure'] ?? ($tlsSettings['allow_insecure'] ?? 0)) == 1 ? 'true' : 'false';
        $sni = $server['server_name'] ?? ($tlsSettings['server_name'] ?? '');

        $config = [
            "{$server['name']}=anytls",
            "{$server['host']}",
            "{$server['port']}",
            $password,
            "skip-cert-verify={$allowInsecure}",
        ];

        if ($sni) {
            $config[] = "sni={$sni}";
        }
        Helper::appendTlsCertificateFingerprint($config, $server, 'server-cert-fingerprint-sha256');
        $config[] = "reuse=false";

        $uri = implode(', ', $config);
        $uri .= "\r\n";
        return $uri;
    }
}

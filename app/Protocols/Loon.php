<?php

namespace App\Protocols;

use App\Utils\Helper;

class Loon
{
    public $flag = 'loon';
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
        // Example: Loon/529 CFNetwork/1399 Darwin/22.1.0
        // Loon/853 CFNetwork/3826.500.131 Darwin/24.5.0
        if (preg_match('/Loon(?:\/([\d.]+))?/', $userAgent, $matches)) {
            $uaVersion = isset($matches[1]) ? (float)$matches[1] : null; // 获取版本号（浮点数）

            if (empty($uaVersion)) {
                return $this->handleOldClient();
            }

            $minAppVer = 853;
            if ($uaVersion < $minAppVer) {
                return $this->handleOldClient();
            }
        } else {
            return $this->handleOldClient();
        }

        $uri = '';
        $upload = $user['u'] ?? 0;
        $download = $user['d'] ?? 0;
        $total = $user['transfer_enable'] ?? 0;
        $expire = $user['expired_at'] ?? 0;
        $uuid = $user['uuid'] ?? '';

        foreach ($servers as $item) {
            // 处理 v2node 协议
            if (($item['type'] ?? null) === 'v2node' && isset($item['protocol'])) {
                $item['type'] = $item['protocol'];
            }

            // Emoji 处理
            $item['name'] = $emoji ? Helper::addEmoji($item['name']) : $item['name'];

            // 提前过滤不支持的传输协议 (Loon 不支持 gRPC, HTTPUpgrade, mKCP, XHTTP)
            $network = $item['network'] ?? 'tcp';
            if (in_array($network, ['grpc', 'httpupgrade', 'kcp', 'xhttp'])) {
                continue;
            }

            switch ($item['type']) {
                case 'shadowsocks':
                    $uri .= self::buildShadowsocks($uuid, $item);
                    break;
                case 'vmess':
                    $uri .= self::buildVmess($uuid, $item);
                    break;
                case 'vless':
                    $uri .= self::buildVless($uuid, $item);
                    break;
                case 'trojan':
                    $uri .= self::buildTrojan($uuid, $item);
                    break;
                case 'anytls':
                    $uri .= self::buildAnyTLS($uuid, $item);
                    break;
                case 'hysteria':
                    // Loon 只支持 HY2
                    if ((int) ($item['version'] ?? 1) !== 2) {
                        continue 2;
                    }
                    $uri .= self::buildHysteria2($uuid, $item);
                    break;
                case 'hysteria2':
                    $uri .= self::buildHysteria2($uuid, $item);
                    break;
            }

        }
        return response($uri)->header('subscription-userinfo',
            "upload={$upload}; download={$download}; total={$total}; expire={$expire}"
        );
    }

    /** 生成仅含升级提示的旧版客户端订阅。 */
    private static function handleOldClient()
    {
        $messages = [
            "Loon 版本太低已失效",
            "请在 App Store 中更新至最新版本",
            "更新完毕后需手动更新订阅方可使用",
            "请今后务必保持使用最新版本客户端",
            "不要再等不能用了再更新",
            "新版会带来新特性支持",
            "并解决潜在的安全问题",
            "代理工具，保持更新是很有必要的"
        ];

        $uri = '';

        foreach ($messages as $msg) {
            $uri .= "{$msg}=vmess,demo.com,1,auto,\"00000000-0000-0000-0000-000000000000\",transport=tcp,alterId=0\r\n";
        }

        return $uri;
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

        // ss2022 处理
        if (in_array($server['cipher'], ['2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm'])) {
            $length = ($server['cipher'] === '2022-blake3-aes-128-gcm') ? 16 : 32;
            $serverKey = Helper::getServerKey($server['created_at'], $length);
            $userKey = Helper::uuidToBase64($password, $length);
            $password = "{$serverKey}:{$userKey}";
        }

        // 配置生成
        $config = [
            "{$server['name']}=Shadowsocks",
            "{$server['host']}",
            "{$server['port']}",
            "{$server['cipher']}",
            "{$password}"
        ];

        // 传输层
        $network = $server['network'] ?? 'tcp';
        $tlsSettings = $server['tls_settings'] ?? [];

        $shadowTlsEnabled = (int)($server['tls'] ?? 0) === 3 && ($tlsSettings['plugin'] ?? null) === 'shadow-tls';
        if ($network === 'http' && !$shadowTlsEnabled) {
            $config[] = 'obfs-name=http';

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
            $config[] = 'shadow-tls-password=' . ($tlsSettings['shadow_tls_password'] ?? '');
            $config[] = "shadow-tls-sni={$shadowTlsSni}";
            $config[] = 'shadow-tls-version=' . ($tlsSettings['shadow_tls_version'] ?? 2);
            if (!empty($server['server_port'])) {
                $config[] = "udp-port={$server['server_port']}";
            }
        }

        $config[] = 'fast-open=false';
        $config[] = 'udp=true';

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

        $netSettings = $server['network_settings'] ?? [];
        $security = ($netSettings['security'] ?? '') ?: 'auto';

        // VMess 的加密方式和 UUID 是位置参数。
        $config = [
            "{$server['name']}=vmess",
            "{$server['host']}",
            "{$server['port']}",
            $security,
            "\"{$uuid}\"",
            'fast-open=true',
            'udp=true',
            'alterId=0'
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $isTls = !empty($server['tls']);
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($isTls) {
            Helper::appendTlsCertificateFingerprint($config, $server, 'tls-cert-sha256');
            $config[] = 'over-tls=true';
            if ($allowInsecure) {
                $config[] = 'skip-cert-verify=true';
            }
            if ($sni) {
                $config[] = "sni={$sni}";
            }
        } else {
            $config[] = 'over-tls=false';
        }

        // 传输层类型
        if ($network === 'ws') {
            $config[] = 'transport=ws';
        } elseif ($network === 'tcp') {
            // TCP + No TLS (检查是否为 HTTP)。
            $header = $netSettings['header'] ?? [];
            if (($header['type'] ?? '') === 'http') {
                $config[] = 'transport=http';
            } else {
                // TCP / TCP + TLS etc...
                $config[] = 'transport=tcp';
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

        if ($host) $config[] = "host={$host}";
        if ($path) $config[] = "path={$path}";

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
            "{$uuid}",
            'fast-open=true',
            'udp=true'
        ];

        if (!empty($server['encryption']) && isset($server['encryption_settings']) && !empty($server['encryption_settings'])) {
            // Loon does not support VLESS encryption?
            return '';
        }

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $isTls = !empty($server['tls']);
        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        if ($isTls) {
            Helper::appendTlsCertificateFingerprint($config, $server, 'tls-cert-sha256');
            $config[] = 'over-tls=true';
            if ($allowInsecure) {
                $config[] = 'skip-cert-verify=true';
            }
            if ($sni) {
                $config[] = "sni={$sni}";
            }
            if (!empty($server['flow'])) {
                $config[] = "flow={$server['flow']}";
            }

            // REALITY
            if ($server['tls'] == 2) {
                if (isset($tlsSettings['public_key'])) $config[] = "public-key={$tlsSettings['public_key']}";
                if (isset($tlsSettings['short_id'])) $config[] = "short-id={$tlsSettings['short_id']}";
            }
        } else {
            $config[] = 'over-tls=false';
        }

        // 传输层类型
        if ($network === 'ws') {
            $config[] = 'transport=ws';
        } elseif ($network === 'tcp') {
            // TCP + No TLS (检查是否为 HTTP)。
            $header = $netSettings['header'] ?? [];
            if (($header['type'] ?? '') === 'http') {
                $config[] = 'transport=http';
            } else {
                // TCP / TCP + TLS etc...
                $config[] = 'transport=tcp';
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

        if ($host) $config[] = "host={$host}";
        if ($path) $config[] = "path={$path}";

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
            "{$password}",
            'fast-open=true',
            'udp=true'
        ];

        $tlsSettings = $server['tls_settings'] ?? [];
        $netSettings = $server['network_settings'] ?? [];
        $network = $server['network'] ?? 'tcp';

        $sni = $tlsSettings['server_name'] ?? null;
        $allowInsecure = $tlsSettings['allow_insecure'] ?? false;

        // 传输层类型
        if ($network === 'ws') {
            $config[] = 'transport=ws';
        } elseif ($network === 'tcp') {
            // TCP + No TLS (检查是否为 HTTP)。
            $header = $netSettings['header'] ?? [];
            if (($header['type'] ?? '') === 'http') {
                $config[] = 'transport=http';
            } else {
                // TCP / TCP + TLS etc...
                $config[] = 'transport=tcp';
            }
        }

        // 传输层参数 (Host/Path)
        if ($network === 'ws') {
            $host = Helper::getWebSocketHost($netSettings);
            $path = $netSettings['path'] ?? null;

            if ($host) $config[] = "host={$host}";
            if ($path) $config[] = "path={$path}";
        }

        if ($sni) {
            $config[] = "sni={$sni}";
        }
        if ($allowInsecure) {
            $config[] = 'skip-cert-verify=true';
        }

        $config = array_filter($config);
        Helper::appendTlsCertificateFingerprint($config, $server, 'tls-cert-sha256');
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    // 参考文档: https://nsloon.app/docs/Node/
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
        // Loon 暂不支持端口跳跃，将使用第一个端口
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
            "password={$password}",
            // "download-bandwidth={$server['up_mbps']}",
            'fast-open=true',
            'udp=true'
        ];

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
        Helper::appendTlsCertificateFingerprint($config, $server, 'tls-cert-sha256');
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    /** 生成 AnyTLS 节点及其 TLS 参数。 */
    public static function buildAnytls($password, $server)
    {
        $config = [
            "{$server['name']}=anytls",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
            "udp=true"
        ];
        $tlsSettings = $server['tls_settings'] ?? [];
        $sni = $server['server_name'] ?? $tlsSettings['server_name'] ?? '';
        if ($sni) {
            $config[] = "sni={$sni}";
        }
        $insecure = $server['insecure'] ?? $tlsSettings['allow_insecure'] ?? 0;
        $config[] = 'skip-cert-verify=' . ($insecure ? 'true' : 'false');

        Helper::appendTlsCertificateFingerprint($config, $server, 'tls-cert-sha256');
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }
}

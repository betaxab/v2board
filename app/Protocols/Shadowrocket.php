<?php

namespace App\Protocols;

use App\Utils\Helper;

class Shadowrocket
{
    public $flag = 'shadowrocket';
    private $servers;
    private $user;

    /** 保存订阅用户、节点列表和客户端选项。 */
    public function __construct($user, $servers)
    {
        $this->user = $user;
        $this->servers = $servers;
    }

    /** 按客户端要求生成订阅内容。 */
    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;

        $userAgent = request()->userAgent() ?? '';

        // Shadowrocket/2515 CFNetwork/3826.400.120 Darwin/24.3.0 iPhone14,5
        if (preg_match('/Shadowrocket(?:\/([\d.]+))?/', $userAgent, $matches)) {
            $uaVersion = isset($matches[1]) ? (float)$matches[1] : null; // 获取版本号（浮点数）

            if (empty($uaVersion)) {
                return $this->handleOldClient();
            }

            $minAppVer = 2615;
            if ($uaVersion < $minAppVer) {
                return $this->handleOldClient();
            }
        } else {
            return $this->handleOldClient();
        }

        $uri = '';
        //display remaining traffic and expire date
        $upload = round($user['u'] / (1024*1024*1024), 2);
        $download = round($user['d'] / (1024*1024*1024), 2);
        $totalTraffic = round($user['transfer_enable'] / (1024*1024*1024), 2);
        $expiredDate = $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d', $user['expired_at']);
        $uri .= "STATUS=🚀↑:{$upload}GB,↓:{$download}GB,TOT:{$totalTraffic}GB💡Expires:{$expiredDate}\r\n";

        foreach ($servers as $server) {
            $server['name'] = Helper::addEmoji($server['name']);

            if ($server['type'] === 'vmess' || ($server['type'] === 'v2node' && $server['protocol'] === 'vmess')) {
                $uri .= self::buildVmess($user['uuid'], $server);
            } else {
                $uri .= Helper::buildUri($user['uuid'], $server);
            }
        }
        return base64_encode($uri);
    }

    /** 生成仅含升级提示的旧版客户端订阅。 */
    private static function handleOldClient()
    {
        $name1=rawurlencode("Shadowrocket 版本太低已失效");
        $name2=rawurlencode("请先在 App Store 中更新至最新版本");
        $name3=rawurlencode("然后关闭代理点🔁刷新按钮手动更新一次订阅");
        $name4=rawurlencode("请今后务必保持使用最新版本客户端");
        $name5=rawurlencode("不要再等不能用了再更新");
        $name6=rawurlencode("新版会带来新特性支持");
        $name7=rawurlencode("并解决潜在的安全问题");
        $name8=rawurlencode("代理工具，保持更新是很有必要的");
        $uri="ss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name1}\r\nss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name2}\r\nss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name3}\r\nss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name4}\r\nss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name5}\r\nss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name6}\r\nss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name7}\r\nss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$name8}\r\n";
        return base64_encode($uri);
    }


    /** 生成 VMess 节点并兼容旧版传输和 TLS 字段。 */
    public static function buildVmess($uuid, $server)
    {
        $server['network'] ??= 'tcp';
        $server['tls'] ??= 0;
        $userinfo = base64_encode('auto:' . $uuid . '@' . $server['host'] . ':' . $server['port']);
        $config = [
            'tfo' => 1,
            'remark' => $server['name'],
            'alterId' => 0
        ];
        if ($server['tls']) {
            $config['tls'] = 1;
            $tlsSettings = $server['tls_settings'] ?? ($server['tlsSettings'] ?? []);
            $config['allowInsecure'] = (int)($tlsSettings['allow_insecure'] ?? $tlsSettings['allowInsecure'] ?? 0);
            $config['peer'] = $tlsSettings['server_name'] ?? $tlsSettings['serverName'] ?? '';
        }
        if ($server['network'] === 'tcp') {
            $tcpSettings = $server['network_settings'] ?? ($server['networkSettings'] ?? []);
            if (isset($tcpSettings['header']['type']) && !empty($tcpSettings['header']['type']))
                $config['obfs'] = $tcpSettings['header']['type'];
            if (isset($tcpSettings['header']['request']['path'][0]) && !empty($tcpSettings['header']['request']['path'][0]))
                $config['path'] = $tcpSettings['header']['request']['path'][0];
            if (isset($tcpSettings['header']['request']['headers']['Host'][0]))
                $config['obfsParam'] = $tcpSettings['header']['request']['headers']['Host'][0];
        }
        if ($server['network'] === 'ws') {
            $config['obfs'] = "websocket";
            $wsSettings = $server['network_settings'] ?? ($server['networkSettings'] ?? []);
            if (isset($wsSettings['path']) && !empty($wsSettings['path']))
                $config['path'] = $wsSettings['path'];
            if (isset($wsSettings['headers']['Host']) && !empty($wsSettings['headers']['Host']))
                $config['obfsParam'] = $wsSettings['headers']['Host'];
            if (isset($wsSettings['security']))
                $config['method'] = $wsSettings['security'];
        }
        if ($server['network'] === 'grpc') {
            $config['obfs'] = "grpc";
            $grpcSettings = $server['network_settings'] ?? ($server['networkSettings'] ?? []);
            if (isset($grpcSettings['serviceName']) && !empty($grpcSettings['serviceName']))
                $config['path'] = $grpcSettings['serviceName'];
            if (isset($tlsSettings)) {
                $config['host'] = $tlsSettings['server_name'] ?? $tlsSettings['serverName'] ?? '';
            } else {
                $config['host'] = $server['host'];
            }
        }
        $query = http_build_query($config, '', '&', PHP_QUERY_RFC3986);
        $uri = "vmess://{$userinfo}?{$query}";
        $uri .= "\r\n";
        return $uri;
    }

}

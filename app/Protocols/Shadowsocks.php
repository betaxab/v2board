<?php

namespace App\Protocols;

use App\Utils\Helper;

class Shadowsocks
{
    public $flag = 'shadowsocks';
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

        $configs = [];
        $subs = [];
        $subs['servers'] = [];
        $subs['bytes_used'] = '';
        $subs['bytes_remaining'] = '';

        $bytesUsed = $user['u'] + $user['d'];
        $bytesRemaining = $user['transfer_enable'] - $bytesUsed;

        foreach ($servers as $item) {
            if ($item['type'] === 'v2node') {
                $item['type'] = $item['protocol'];
            }
            // SIP008 无法表示 ShadowTLS，避免下发无法直连的节点。
            if ((int) ($item['tls'] ?? 0) === 3 && ($item['tls_settings']['plugin'] ?? null) === 'shadow-tls') {
                continue;
            }
            $item['name'] = $emoji ? Helper::addEmoji($item['name']) : $item['name'];

            if ($item['type'] === 'shadowsocks'
                && in_array($item['cipher'], ['aes-128-gcm', 'aes-256-gcm', 'aes-192-gcm', 'chacha20-ietf-poly1305'])
            ) {
                array_push($configs, self::SIP008($item, $user));
            }
        }

        $subs['version'] = 1;
        $subs['bytes_used'] = $bytesUsed;
        $subs['bytes_remaining'] = $bytesRemaining;
        $subs['servers'] = array_merge($subs['servers'] ? $subs['servers'] : [], $configs);

        return json_encode($subs, JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    }

    /** 将 Shadowsocks 节点转换为 SIP008 格式。 */
    public static function SIP008($server, $user)
    {
        $config = [
            "id" => $server['id'],
            "remarks" => $server['name'],
            "server" => $server['host'],
            "server_port" => $server['port'],
            "password" => $user['uuid'],
            "method" => $server['cipher']
        ];
        return $config;
    }
}

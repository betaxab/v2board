<?php

namespace App\Protocols;

use App\Utils\Helper;

class SagerNet
{
    public $flag = 'sagernet';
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

        $uri = '';

        foreach ($servers as $server) {
            $type = $server['type'] === 'v2node' ? $server['protocol'] : $server['type'];
            if ($type === 'hysteria' && (int) ($server['version'] ?? 1) !== 2) {
                continue;
            }
            $server['name'] = $emoji ? Helper::addEmoji($server['name']) : $server['name'];

            $uri .= Helper::buildUri($user['uuid'], $server);
        }
        return base64_encode($uri);
    }

}

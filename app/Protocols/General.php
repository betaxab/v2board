<?php

namespace App\Protocols;

use App\Utils\Helper;

class General
{
    public $flag = 'general';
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

        if (empty($servers)) {
            return '';
        }

        array_unshift($servers, array_merge($servers[0], [
            'name' => "请重新导入网站使用文档中相关客户端的订阅",
        ]));
        array_unshift($servers, array_merge($servers[0], [
            'name' => "如为 Passwall 或 SSRPlus 等",
        ]));
        array_unshift($servers, array_merge($servers[0], [
            'name' => "请尽快考虑更换，我们将于近期停止对其支持",
        ]));
        array_unshift($servers, array_merge($servers[0], [
            'name' => "不受支持的客户端",
        ]));

        $emoji = (bool) $this->emoji;

        $uri = '';

        foreach ($servers as $server) {
            $server['name'] = $emoji ? Helper::addEmoji($server['name']) : $server['name'];

            $uri .= Helper::buildUri($user['uuid'], $server);
        }
        return base64_encode($uri);
    }
}

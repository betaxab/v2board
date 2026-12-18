<?php

namespace App\Protocols;

use App\Utils\Helper;

class V2rayNG
{
    public $flag = 'v2rayng';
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
        $clientUA = request()->userAgent() ?? '';
        if (preg_match('~v2rayNG/v?(\d+(?:\.\d+)*)~i', $clientUA, $matches)) {
            if (version_compare($matches[1], '1.7.20', '<')) {
                return $this->handleOldClient();
            }
        } elseif (stripos($clientUA, 'Mozilla') !== false) {
            return $this->handleOldClient();
        }

        $uri = '';

        foreach ($servers as $server) {
            $server['name'] = $emoji ? Helper::addEmoji($server['name']) : $server['name'];

            $uri .= Helper::buildUri($user['uuid'], $server);
        }
        return base64_encode($uri);
    }

    /** 生成仅含升级提示的旧版客户端订阅。 */
    private static function handleOldClient()
    {
        $messages = [
            "V2rayNG 已过期失效",
            "请在网站使用文档处下载最新版本",
            "更新完毕后需手动更新订阅方可使用",
            "请今后务必保持使用最新版本客户端",
            "不要再等不能用了再更新",
            "新版会带来新特性支持",
            "并解决潜在的安全问题",
            "代理工具，保持更新是很有必要的"
        ];

        $uri = '';

        foreach ($messages as $msg) {
            $msg_encode = rawurlencode($msg);
            $uri .= "ss://YWVzLTI1Ni1nY206MDAwMDAwMDAtMDAwMC0wMDAwLTAwMDAtMDAwMDAwMDAwMDAw@demo.com:1#{$msg_encode}\r\n";
        }

        return base64_encode($uri);
    }

}

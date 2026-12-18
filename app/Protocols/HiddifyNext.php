<?php

namespace App\Protocols;

use App\Utils\Helper;

class HiddifyNext
{
    public $flag = 'hiddifynext';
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
        $appName = config('v2board.app_name', 'V2Board');
        $base64AppName = base64_encode($appName);
        $emoji = (bool) $this->emoji;

        // HiddifyNext/1.1.1 (windows) like ClashMeta v2ray sing-box
        // HiddifyNext/2.5.7 (windows) like ClashMeta v2ray sing-box
        $uri = '';

        foreach ($servers as $server) {
            $server['name'] = $emoji ? Helper::addEmoji($server['name']) : $server['name'];

            $uri .= Helper::buildUri($user['uuid'], $server);
        }
        return response(base64_encode($uri), 200, [
            'Profile-Title' => "base64:{$base64AppName}",
            'subscription-userinfo' => sprintf('upload=%d; download=%d; total=%d; expire=%d',
                $user['u'], $user['d'], $user['transfer_enable'], $user['expired_at'] ?? 0),
            'profile-update-interval' => '24',
            'profile-web-page-url' => (string) config('v2board.app_url'),
            'Content-Disposition' => "attachment;filename*=UTF-8''" . rawurlencode($appName),
        ]);
    }
}

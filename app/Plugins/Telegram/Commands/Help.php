<?php

namespace App\Plugins\Telegram\Commands;

use App\Plugins\Telegram\Telegram;

class Help extends Telegram {
    public $command = '/help';
    public $description = 'Help';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        $appName = config('v2board.app_name', 'V2Board');
        $commands = [
            "/bind `订阅地址` - 绑定您的 {$appName} 账号",
            '/datausage - 查询流量信息',
            '/duedate - 查询到期日期',
            "/getlatesturl - 获取 {$appName} 最新网址",
            '/unbind - 解绑账号'
        ];
        $text = implode(PHP_EOL, $commands);
        $text = "您可以使用以下命令：\n\n{$text}";
        $telegramService->sendMessage($message->chat_id, $text, 'markdown');
    }
}

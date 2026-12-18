<?php

namespace App\Plugins\Telegram\Commands;

use App\Models\User;
use App\Plugins\Telegram\Telegram;
use App\Utils\Helper;

class Traffic extends Telegram {
    public $command = '/datausage';
    public $description = '查询您的流量信息';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        if ($message->is_private) {
            $userid = $message->chat_id;
        } else {
            $userid = $message->from_id;
        }

        $reply_to_message_id = $message->message_id;
        $timer = 10;
        $user = User::where('telegram_id', $userid)->first();
        if (!$user) {
            $telegramService->sendReplyMessage($message->chat_id, $reply_to_message_id, '没有查询到您的用户信息，请先绑定账号', 'markdown');
            return;
        }
        $transferEnable = Helper::trafficConvert($user->transfer_enable);
        $up = Helper::trafficConvert($user->u);
        $down = Helper::trafficConvert($user->d);
        $remaining = Helper::trafficConvert($user->transfer_enable - ($user->u + $user->d));
        $text = "🚥流量查询\n———————————————\n订阅流量：`{$transferEnable}`\n已用上行：`{$up}`\n已用下行：`{$down}`\n剩余流量：`{$remaining}`";

        if (!$message->is_private) {
            $text = "{$text}\n———————————————\n本条消息 ${timer} 秒后自毁";
        }
        $newMsgResponse = $telegramService->sendReplyMessage($message->chat_id, $reply_to_message_id, $text,  'markdown');

        if (!$message->is_private) {
            //$telegramService->selfDestructMessage($message->chat_id, $reply_to_message_id, $timer);
            $telegramService->selfDestructMessage($message->chat_id, $newMsgResponse->result->message_id, $timer);
        }
    }
}

<?php

namespace App\Plugins\Telegram\Commands;

use App\Models\User;
use App\Plugins\Telegram\Telegram;

class DueDate extends Telegram {
    public $command = '/duedate';
    public $description = '查询订阅到期日期';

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
        $resetDay = self::getResetDay($user);
        $expiredDate = date('Y-m-d', $user['expired_at']);
        $daysRemaining = floor(($user['expired_at'] - time()) / 86400);

        $text = "💡到期日期查询\n———————————————\n到期日期：`{$expiredDate}`\n距离到期日期还有：`{$daysRemaining}` 天\n距离流量重置日期还有：`{$resetDay}` 天";

        if (!$message->is_private) {
            $text = "{$text}\n———————————————\n本条消息 ${timer} 秒后自毁";
        }
        $newMsgResponse = $telegramService->sendReplyMessage($message->chat_id, $reply_to_message_id, $text,  'markdown');

        if (!$message->is_private) {
            $telegramService->selfDestructMessage($message->chat_id, $newMsgResponse->result->message_id, $timer);
        }
    }

    private static function getResetDay($user)
    {
        if ($user->expired_at <= time() || $user->expired_at === NULL) return null;
        // if reset method is not reset
        if (isset($user->plan->reset_traffic_method) && $user->plan->reset_traffic_method === 2) return null;
        $day = date('d', $user->expired_at);
        $today = date('d');
        $lastDay = date('d', strtotime('last day of +0 months'));

        if ((int)config('v2board.reset_traffic_method') === 0 ||
            (isset($user->plan->reset_traffic_method) && $user->plan->reset_traffic_method === 0))
        {
            return $lastDay - $today;
        }
        if ((int)config('v2board.reset_traffic_method') === 1 ||
            (isset($user->plan->reset_traffic_method) && $user->plan->reset_traffic_method === 1))
        {
            if ((int)$day >= (int)$today && (int)$day >= (int)$lastDay) {
                return $lastDay - $today;
            }
            if ((int)$day >= (int)$today) {
                return $day - $today;
            } else {
                return $lastDay - $today + $day;
            }
        }
        return null;
    }
}

<?php

namespace App\Plugins\Telegram\Commands;

use App\Models\User;
use App\Plugins\Telegram\Telegram;

class MotherFucker extends Telegram {
    public $command = '/motherfucker';
    public $description = 'text';

    public function handle($message, $match = []) {
        $telegramService = $this->telegramService;
        $tes = json_encode($message, JSON_UNESCAPED_SLASHES);
        $text = "Answer: {$tes}";
        $newMsgResponse = $telegramService->sendReplyMessage($message->chat_id, $message->message_id, $text, 'markdown');

        //$telegramService->selfDestructMessage($message->chat_id, $newMsgResponse->result->message_id, 0);

    }
}

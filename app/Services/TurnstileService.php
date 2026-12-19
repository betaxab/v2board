<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TurnstileService
{
    public function validate(mixed $token): bool
    {
        $secret = config('v2board.recaptcha_key');
        if (!is_string($secret) || trim($secret) === '') {
            return false;
        }
        if (!is_string($token) || trim($token) === '' || strlen($token) > 2048) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(10)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                ]);
        } catch (ConnectionException) {
            return false;
        }

        return $response->successful() && $response->json('success') === true;
    }
}

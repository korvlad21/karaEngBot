<?php

namespace App;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class Telegram
{
    public function configured(): bool
    {
        $token = config('telegram.token');
        $secret = config('telegram.webhook_secret');
        return is_string($token) && trim($token) !== ''
            && is_string($secret) && preg_match('/^[A-Za-z0-9_-]{1,256}$/D', $secret);
    }

    public function setWebhook(string $url): void
    {
        $this->request('setWebhook', [
            'url' => $url,
            'secret_token' => config('telegram.webhook_secret'),
            'allowed_updates' => ['message'],
            'max_connections' => 1,
        ]);
    }

    public function send(int $chat, string $text, array $buttons): void
    {
        $data = ['chat_id' => $chat, 'text' => $text];
        if ($buttons) {
            $data['reply_markup'] = [
                'keyboard' => $buttons,
                'resize_keyboard' => true,
                'one_time_keyboard' => true,
            ];
        }
        $this->request('sendMessage', $data);
    }

    private function request(string $method, array $data): void
    {
        $token = config('telegram.token');
        $cooldown = isset($data['chat_id']) ? 'telegram:'.hash('sha256', $token).':retry:'.$data['chat_id'] : null;
        if ($cooldown && Cache::has($cooldown)) {
            throw new RuntimeException('Telegram просит повторить запрос позже', 429);
        }

        $url = 'https://api.telegram.org/bot'.$token.'/'.$method;
        $response = Http::connectTimeout(3)->timeout(8)->post($url, $data);
        if ($response->successful() && $response->json('ok')) {
            return;
        }

        $code = (int) ($response->json('error_code') ?? $response->status());
        if ($code === 429 && $cooldown) {
            Cache::put($cooldown, true, max(1, (int) $response->json('parameters.retry_after', 1)));
        }
        if ($method === 'sendMessage' && in_array($code, [400, 403], true)) {
            Log::warning("Telegram отклонил отправку ($code).");
            return;
        }
        throw new RuntimeException('Ошибка Telegram API', $code);
    }
}

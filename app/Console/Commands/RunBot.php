<?php

namespace App\Console\Commands;

use App\Quiz;
use App\Reports;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class RunBot extends Command
{
    protected $signature = 'bot:run {--once : Обработать один пакет сообщений и выйти}';
    protected $description = 'Получать сообщения Telegram через long polling';

    public function handle(Quiz $quiz, Reports $reports): int
    {
        $token = config('telegram.token');
        if (!$token) {
            $this->warn('Добавьте TELEGRAM_BOT_TOKEN в .env и запустите бота.');
            return self::SUCCESS;
        }

        $key = 'offset:'.hash('sha256', $token);
        $once = $this->option('once');
        $this->info('Получаю сообщения Telegram…');
        do {
            try {
                $updates = $this->request('getUpdates', [
                    'offset' => (int) Cache::get($key, 0),
                    'timeout' => $once ? 0 : 30,
                    'limit' => 1,
                    'allowed_updates' => ['message'],
                ]);
                foreach ($updates as $update) {
                    $message = $update['message'] ?? [];
                    if (isset($message['text'], $message['from']['id'])) {
                        $report = $reports->handle($message);
                        [$text, $buttons] = $report === null
                            ? $quiz->handle($update['update_id'], $message)
                            : [$report, []];
                        $this->send($message['chat']['id'], $text, $buttons);
                    }
                    Cache::put($key, $update['update_id'] + 1, 86400);
                }
            } catch (Throwable $error) {
                // Текст исключений HTTP может содержать URL с токеном.
                $this->error('Ошибка обработки сообщения — '.get_class($error).' ('.$error->getCode().')');
                if ($once || $error->getCode() === 401) {
                    return self::FAILURE;
                }
                sleep(5);
            }
        } while (!$once);

        return self::SUCCESS;
    }

    private function send(int $chat, string $text, array $buttons): void
    {
        $chunks = mb_str_split($text, 4000);
        foreach ($chunks as $index => $chunk) {
            $data = ['chat_id' => $chat, 'text' => $chunk];
            if ($buttons && $index === array_key_last($chunks)) {
                $data['reply_markup'] = [
                    'keyboard' => $buttons,
                    'resize_keyboard' => true,
                    'one_time_keyboard' => true,
                ];
            }
            $this->request('sendMessage', $data);
        }
    }

    private function request(string $method, array $data): array
    {
        $url = 'https://api.telegram.org/bot'.config('telegram.token').'/'.$method;
        $response = Http::timeout(45)->post($url, $data);
        if ($response->successful() && $response->json('ok')) {
            return $response->json('result');
        }

        $code = (int) ($response->json('error_code') ?? $response->status());
        if ($method === 'sendMessage' && in_array($code, [400, 403], true)) {
            $this->warn("Telegram отклонил отправку ($code).");
            return [];
        }
        if ($code === 429) {
            sleep((int) $response->json('parameters.retry_after', 1));
        }
        throw new \RuntimeException('Ошибка Telegram API', $code);
    }
}

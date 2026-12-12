<?php

namespace App;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TelegramWebhook
{
    private const UPDATE_TTL = 86400;

    public function __construct(
        private Telegram $telegram,
        private Quiz $quiz,
        private Reports $reports,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (!$this->telegram->configured()) {
            return response('', 503);
        }
        $secret = $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if (!hash_equals(config('telegram.webhook_secret'), $secret)) {
            return response('', 403);
        }

        $update = json_decode($request->getContent(), true);
        if (!is_int($update['update_id'] ?? null)) {
            return response('', 400);
        }
        $message = $update['message'] ?? [];
        if (!is_string($message['text'] ?? null) || !is_int($message['from']['id'] ?? null)
            || !is_int($message['chat']['id'] ?? null) || !is_string($message['chat']['type'] ?? null)) {
            return response()->noContent();
        }

        $bot = hash('sha256', config('telegram.token'));
        $chat = $message['chat']['id'];
        $id = $update['update_id'];
        try {
            $handled = Cache::lock("telegram:$bot:chat:$chat", 120)->get(function () use ($bot, $id, $message) {
                $this->reply("telegram:$bot:update:$id", $id, $message);
                return true;
            });
        } catch (Throwable $error) {
            // Исключения HTTP могут содержать URL с токеном бота.
            Log::error('Ошибка webhook Telegram', [
                'update_id' => $id, 'exception_class' => $error::class, 'code' => $error->getCode(),
            ]);
            return response('', 503);
        }

        return $handled ? response()->noContent() : response('', 503);
    }

    private function reply(string $key, int $id, array $message): void
    {
        // Уникальные update_id редко читаются повторно, поэтому удаляем истёкшие записи порциями.
        DB::table('cache')->where('expiration', '<=', now()->timestamp)
            ->orderBy('expiration')->limit(100)->delete();

        // Фиксируем прогресс и подготовленный ответ вместе, до обращения к Telegram.
        $pending = DB::transaction(fn () => Cache::remember(
            $key, self::UPDATE_TTL, fn () => $this->prepareReply($id, $message)
        ), 3);

        // При повторной доставке продолжаем с неотправленной части. Пустой массив означает успех.
        while ($pending) {
            [$text, $buttons] = array_shift($pending);
            $this->telegram->send($message['chat']['id'], $text, $buttons);
            Cache::put($key, $pending, self::UPDATE_TTL);
        }
    }

    private function prepareReply(int $id, array $message): array
    {
        if (!in_array((string) $message['from']['id'], config('telegram.ids'), true)) {
            return [['Вам недоступен бот.', []]];
        }

        $report = $this->reports->handle($message);
        [$text, $buttons] = $report === null ? $this->quiz->handle($id, $message) : [$report, []];
        $chunks = mb_str_split($text, 4000);
        $parts = [];
        foreach ($chunks as $index => $chunk) {
            $parts[] = [$chunk, $index === array_key_last($chunks) ? $buttons : []];
        }
        return $parts;
    }
}

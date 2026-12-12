<?php

use App\Player;
use App\Quiz;
use App\Reports;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
restore_exception_handler();

function check(bool $valid, string $reason): void
{
    if (!$valid) {
        throw new RuntimeException($reason);
    }
}

check($app->environment('local'), 'Тест предназначен для локального окружения.');
check(DB::table('words')->count() >= 12, 'Загрузите минимум 12 слов.');
$chat = random_int(10000000000, 99999999999);
$token = 'test-'.bin2hex(random_bytes(12));
config(['telegram.token' => $token, 'telegram.admins' => [(string) $chat]]);
$message = [
    'chat' => ['id' => $chat, 'type' => 'private'],
    'from' => ['id' => $chat, 'username' => 'tester'],
    'text' => '/start',
];
$sent = [];
Http::preventStrayRequests();
Http::fake([
    "https://api.telegram.org/bot$token/getUpdates" => Http::response([
        'ok' => true, 'result' => [['update_id' => 1, 'message' => $message]],
    ]),
    "https://api.telegram.org/bot$token/sendMessage" => function ($request) use (&$sent) {
        $sent[] = $request->data();
        return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
    },
]);

DB::beginTransaction();
try {
    $status = Artisan::call('bot:run', ['--once' => true]);
    check($status === 0, Artisan::output());
    check((int) Cache::get('offset:'.hash('sha256', $token)) === 2, 'Redis не сохранил offset.');
    $keyboard = $sent[0]['reply_markup']['keyboard'];
    check(count($keyboard) === 4 && count(array_merge(...$keyboard)) === 12, 'Ожидалось 12 кнопок.');
    $quiz = new Quiz();
    $message['text'] = '/repeat';
    check($quiz->handle(2, $message) === [$sent[0]['text'], $keyboard], 'Изменился повтор вопроса.');

    $player = Player::findOrFail($chat);
    $first = $player->question;
    check(in_array($first['answer'], array_merge(...$keyboard), true), 'Нет правильной кнопки.');
    $message['text'] = 'ошибка';
    $response = $quiz->handle(3, $message);
    check($response === $quiz->handle(3, $message), 'Повтор обновления изменил вопрос.');
    check($player->refresh()->total_count === 1, 'Ответ учтён дважды.');
    $other = $message;
    $other['chat']['id'] = -$chat;
    $quiz->handle(4, $other);
    check(Player::findOrFail(-$chat)->total_count === 0, 'Нарушена изоляция чатов.');

    for ($i = 2; $i <= 100; $i++) {
        $message['text'] = $player->refresh()->question['answer'];
        [$reply] = $quiz->handle($i + 10, $message);
    }
    check(str_contains($reply, 'Сет(100): 99.00%') && str_contains($reply, 'tester')
        && str_contains($reply, $first['pair']), 'Неверные итоги серии.');
    check($player->refresh()->cycle_true === 0 && $player->mistakes === [], 'Серия не сброшена.');
    $stats = DB::table('word_stats')->where('chat_id', $chat);
    check((int) $stats->sum('win') === 99 && (int) $stats->sum('los') === 1, 'Неверные счётчики слов.');

    $reports = new Reports();
    $message['text'] = "/user_errors $chat";
    check(str_contains($reports->handle($message), $first['answer']), 'Ошибка не попала в отчёт.');
    foreach (['/stats', '/wrong_words', '/problem_words'] as $command) {
        $message['text'] = $command;
        check(str_contains($reports->handle($message), 'Ошибок'), 'Нет сводки '.$command);
    }
    $message['from']['id']++;
    check(str_contains($reports->handle($message), 'администратору'), 'Отчёт доступен без прав.');
    echo 'OK — Laravel '.$app->version().', PHP '.PHP_VERSION.', MySQL '.DB::selectOne('SELECT VERSION() AS v')->v.", Redis, 100 ответов и отчёты.\n";
} finally {
    DB::rollBack();
    Cache::forget('offset:'.hash('sha256', $token));
}

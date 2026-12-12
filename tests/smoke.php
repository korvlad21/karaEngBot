<?php

use App\Player;
use App\Quiz;
use App\Reports;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__.'/../vendor/autoload.php';
$_SERVER['APP_URL'] = 'https://bot.example.org';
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
check(Cache::getStore() instanceof DatabaseStore && DB::connection()->getDriverName() === 'mysql',
    'Для теста требуется кеш в MySQL.');
check(DB::table('words')->count() >= 12, 'Загрузите минимум 12 слов.');
$chat = random_int(10000000000, 99999999999);
$token = 'test-'.bin2hex(random_bytes(12));
$secret = bin2hex(random_bytes(32));
$botKey = 'telegram:'.hash('sha256', $token);
$prefix = Cache::getPrefix().$botKey;
config([
    'telegram.token' => $token,
    'telegram.webhook_secret' => $secret,
    'telegram.ids' => [(string) $chat],
    'telegram.admins' => [(string) $chat],
]);
$message = [
    'chat' => ['id' => $chat, 'type' => 'private'],
    'from' => ['id' => $chat, 'username' => 'tester'],
    'text' => '/start',
];
$sent = [];
$registration = null;
$failNext = false;
Http::preventStrayRequests();
Http::fake([
    "https://api.telegram.org/bot$token/setWebhook" => function ($request) use (&$registration) {
        $registration = $request->data();
        return Http::response(['ok' => true, 'result' => true]);
    },
    "https://api.telegram.org/bot$token/sendMessage" => function ($request) use (&$sent, &$failNext) {
        if ($failNext) {
            $failNext = false;
            return Http::response(['ok' => false, 'parameters' => ['retry_after' => 60]], 429);
        }
        $sent[] = $request->data();
        return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
    },
]);

function postUpdate(array $data, string $secret): int
{
    $request = Request::create('/telegram/webhook', 'POST', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secret,
    ], content: json_encode($data, JSON_THROW_ON_ERROR));
    return app(HttpKernel::class)->handle($request)->getStatusCode();
}

DB::beginTransaction();
try {
    $status = Artisan::call('bot:webhook');
    check($status === 0, Artisan::output());
    check($registration['url'] === 'https://bot.example.org/telegram/webhook'
        && $registration['secret_token'] === $secret && $registration['allowed_updates'] === ['message'],
        'Неверные параметры регистрации webhook.');
    $start = ['update_id' => 1, 'message' => $message];
    config(['telegram.webhook_secret' => '']);
    check(postUpdate($start, '') === 503, 'Webhook работает без настроенного секрета.');
    config(['telegram.webhook_secret' => $secret]);
    check(postUpdate($start, 'wrong') === 403, 'Принят неверный секрет.');
    check(postUpdate([], $secret) === 400, 'Принято обновление без ID.');
    check(postUpdate(['update_id' => 2], $secret) === 204, 'Не пропущено служебное обновление.');
    check(!$sent && !Player::find($chat), 'Посторонний запрос изменил игру.');

    $lock = Cache::lock("$botKey:chat:$chat", 120);
    check($lock->get(), 'Не удалось занять чат.');
    $lockRow = DB::table('cache_locks')->where('key', "$prefix:chat:$chat");
    check($lockRow->value('owner') === $lock->owner(), 'Нет блокировки в MySQL.');
    check(postUpdate($start, $secret) === 503 && !$sent && !Player::find($chat),
        'Параллельный запрос прошёл при занятом чате.');
    $lockRow->update(['expiration' => time() - 1]);
    Cache::put("$botKey:update:0", [], 60);
    $expired = DB::table('cache')->where('key', "$prefix:update:0");
    $expired->update(['expiration' => time() - 1]);
    check(postUpdate($start, $secret) === 204, 'Не обработан /start.');
    check(!$lockRow->exists() && !$expired->exists(), 'Остались блокировка или просроченная запись.');
    $expiration = DB::table('cache')->where('key', "$prefix:update:1")->value('expiration');
    check($expiration > time() + 86390 && $expiration <= time() + 86400
        && Cache::get("$botKey:update:1") === [], 'Не сохранена суточная отметка об отправке.');
    check(postUpdate($start, $secret) === 204 && count($sent) === 1, 'Повторная отправка /start.');
    $keyboard = $sent[0]['reply_markup']['keyboard'];
    check(count($keyboard) === 4 && count(array_merge(...$keyboard)) === 12, 'Ожидалось 12 кнопок.');
    $quiz = new Quiz();
    $message['text'] = '/repeat';
    check($quiz->handle(2, $message) === [$sent[0]['text'], $keyboard], 'Изменился повтор вопроса.');

    $player = Player::findOrFail($chat);
    $first = $player->question;
    check(in_array($first['answer'], array_merge(...$keyboard), true), 'Нет правильной кнопки.');
    $message['text'] = 'ошибка';
    $answer = ['update_id' => 3, 'message' => $message];
    $failNext = true;
    check(postUpdate($answer, $secret) === 503, 'Потеряна ошибка Telegram API.');
    check(postUpdate($answer, $secret) === 503 && count($sent) === 1, 'Игнорируется retry_after.');
    check(count(Cache::get("$botKey:update:3")) === 1, 'Потерян неотправленный ответ.');
    $cooldown = DB::table('cache')->where('key', "$prefix:retry:$chat");
    check($cooldown->value('expiration') > time(), 'Не сохранён срок ограничения Telegram.');
    $cooldown->update(['expiration' => time() - 1]);
    check(postUpdate($answer, $secret) === 204 && count($sent) === 2, 'Нет повторной отправки.');
    check(!$cooldown->exists() && Cache::get("$botKey:update:3") === [], 'Не завершена повторная отправка.');
    check($quiz->handle(3, $message) === [$sent[1]['text'], $sent[1]['reply_markup']['keyboard']],
        'Повтор обновления изменил вопрос.');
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
    check(postUpdate($answer, $secret) === 204 && count($sent) === 2
        && $player->refresh()->total_count === 100, 'Повтор старого ответа изменил игру.');
    check(postUpdate(['update_id' => 111, 'message' => $message], $secret) === 204
        && str_contains($sent[2]['text'], $first['answer']) && !isset($sent[2]['reply_markup']),
        'Не отправлен отчёт через webhook.');
    check(str_contains($reports->handle($message), $first['answer']), 'Ошибка не попала в отчёт.');
    foreach (['/stats', '/wrong_words', '/problem_words'] as $command) {
        $message['text'] = $command;
        check(str_contains($reports->handle($message), 'Ошибок'), 'Нет сводки '.$command);
    }
    $denied = $start;
    $denied['update_id'] = 112;
    $denied['message']['from']['id'] = $chat + 1;
    $denied['message']['chat'] = ['id' => -$chat, 'type' => 'group'];
    check(postUpdate($denied, $secret) === 204
        && $sent[3] === ['chat_id' => -$chat, 'text' => 'Вам недоступен бот.'],
        'Посторонний пользователь получил доступ к игре.');
    config(['telegram.ids' => []]);
    check(postUpdate(['update_id' => 113, 'message' => $message], $secret) === 204
        && $sent[4]['text'] === 'Вам недоступен бот.', 'Администратор обошёл пустой список доступа.');
    $message['from']['id']++;
    check(str_contains($reports->handle($message), 'администратору'), 'Отчёт доступен без прав.');
    echo 'OK — Laravel '.$app->version().', PHP '.PHP_VERSION.', MySQL '.DB::selectOne('SELECT VERSION() AS v')->v.", кеш, блокировки, webhook, 100 ответов и отчёты.\n";
} finally {
    DB::rollBack();
}

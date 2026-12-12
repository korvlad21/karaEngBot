<?php

namespace App\Console\Commands;

use App\Telegram;
use Illuminate\Console\Command;
use Throwable;

class SetWebhook extends Command
{
    protected $signature = 'bot:webhook';
    protected $description = 'Зарегистрировать webhook Telegram для APP_URL';

    public function handle(Telegram $telegram): int
    {
        if (!$telegram->configured()) {
            $this->error('Проверьте TELEGRAM_BOT_TOKEN и TELEGRAM_WEBHOOK_SECRET в .env.');
            return self::FAILURE;
        }

        $url = route('telegram.webhook');
        if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $this->error('Задайте публичный HTTPS-адрес в APP_URL.');
            return self::FAILURE;
        }

        try {
            $telegram->setWebhook($url);
        } catch (Throwable $error) {
            $this->error('Ошибка регистрации webhook — '.$error::class.' ('.$error->getCode().')');
            return self::FAILURE;
        }
        $this->info("Webhook зарегистрирован — $url");
        return self::SUCCESS;
    }
}

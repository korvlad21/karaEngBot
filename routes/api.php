<?php

use App\TelegramWebhook;
use Illuminate\Support\Facades\Route;

Route::post('/telegram/webhook', TelegramWebhook::class)->name('telegram.webhook');

<?php

return [
    'token' => env('TELEGRAM_BOT_TOKEN'),
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    'ids' => array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_IDS')))),
    'admins' => array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_ADMIN_IDS')))),
];

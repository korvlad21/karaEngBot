<?php

return [
    'token' => env('TELEGRAM_BOT_TOKEN'),
    'admins' => array_filter(array_map('trim', explode(',', (string) env('TELEGRAM_ADMIN_IDS')))),
];

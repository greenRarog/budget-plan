<?php

// Сервис ключей (OpenBao, модуль Transit). Общий ключ приложения для финансовых данных не используется.
return [
    'url' => env('KEYS_URL', 'http://keys:8200'),
    // Токен читается из файла при каждом обращении, чтобы его можно было сменить без перезапуска.
    'token_file' => env('KEYS_TOKEN_FILE', '/run/keys/app-token'),
    'mount' => env('KEYS_MOUNT', 'transit'),
    'timeout' => (float) env('KEYS_TIMEOUT', 3),
];

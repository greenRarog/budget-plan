<?php

use App\Http\Middleware\VerifyCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

// Вход только по cookie сессии для интерфейса на том же сайте. Токены доступа не выдаются.
return [
    'stateful' => array_filter(explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', 'localhost:3000'))),
    'guard' => ['web'],
    'expiration' => null,
    'token_prefix' => '',
    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => VerifyCsrf::class,
    ],
];

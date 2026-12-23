<?php

namespace App\Providers;

use App\Account\DeletionLedger;
use App\Keys\KeyService;
use App\Keys\OpenBaoKeyService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Одна реализация сервиса ключей для всех окружений, включая локальное и тестовое.
        $this->app->bind(KeyService::class, fn ($app) => new OpenBaoKeyService(
            $app->make(Factory::class),
            (string) config('keys.url'),
            (string) config('keys.token_file'),
            (string) config('keys.mount'),
            (float) config('keys.timeout'),
        ));
        $this->app->singleton(DeletionLedger::class, fn () => new DeletionLedger((string) config('deletions.ledger')));
    }

    public function boot(): void
    {
        // Режим отладки показывает данные запроса в ответах об ошибках.
        if ($this->app->environment('production') && config('app.debug')) {
            throw new RuntimeException('Режим отладки запрещён в рабочем окружении.');
        }

        // Токены доступа не выдаются и не принимаются: вход только по cookie сессии.
        Sanctum::getAccessTokenFromRequestUsing(fn () => null);

        // Попытки считаются отдельно по каждому действию и адресу, и вместе по адресу сети.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(20)->by('auth:' . $request->ip()),
            Limit::perMinute(5)->by(implode('|', [
                'auth',
                $request->route()?->uri() ?? '',
                sha1(mb_strtolower(trim((string) $request->input('email')))),
                $request->ip(),
            ])),
        ]);
        RateLimiter::for('mail', fn (Request $request) => Limit::perMinute(3)->by('mail:' . ($request->user()?->id ?? $request->ip())));
        // Сборка PDF нагружает сервер: не больше 20 файлов в минуту на владельца.
        RateLimiter::for('pdf', fn (Request $request) => Limit::perMinute(20)->by('pdf:' . ($request->user()?->id ?? $request->ip())));

        // Письма содержат только ссылки. Финансовых данных в письмах нет.
        VerifyEmail::toMailUsing(fn (object $user, string $url) => (new MailMessage())
            ->subject('Подтвердите адрес')
            ->greeting('Здравствуйте!')
            ->line('Чтобы открыть бюджет, подтвердите этот адрес.')
            ->action('Подтвердить адрес', $url)
            ->line('Если вы не регистрировались, ничего делать не нужно.')
            ->salutation('Плановая экономика'));

        ResetPassword::createUrlUsing(fn (object $user, string $token) => config('app.frontend_url')
            . '/reset-password?token=' . urlencode($token) . '&email=' . urlencode($user->getEmailForPasswordReset()));
        ResetPassword::toMailUsing(fn (object $user, string $token) => (new MailMessage())
            ->subject('Смена пароля')
            ->greeting('Здравствуйте!')
            ->line('По этой ссылке можно задать новый пароль. Она действует один час.')
            ->action('Задать новый пароль', config('app.frontend_url')
                . '/reset-password?token=' . urlencode($token) . '&email=' . urlencode($user->getEmailForPasswordReset()))
            ->line('Если вы не просили сменить пароль, ничего делать не нужно. Данные бюджета от пароля не зависят.')
            ->salutation('Плановая экономика'));
    }
}

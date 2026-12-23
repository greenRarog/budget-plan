<?php

namespace Tests;

use App\Keys\KeyService;
use App\Keys\OpenBaoKeyService;
use App\Models\Budget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

/**
 * Тесты идут на отдельной базе и на настоящем сервисе ключей из Docker Compose.
 * Все адреса, пароли и суммы вымышлены.
 *
 * Запросы ведут себя как браузер: у каждого «браузера» свой набор cookie, вход держится
 * только на cookie сессии, изменяющие запросы несут метку защиты от подделки.
 * Между запросами ничего не остаётся в памяти приложения.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected const string PASSWORD = 'correct horse battery';

    /** @var array<string, array<string, string>> */
    private array $jars = ['default' => []];

    private string $browser = 'default';

    protected bool $sendCsrfToken = true;

    protected function setUp(): void
    {
        parent::setUp();
        // Запросы идут как из интерфейса: с его адреса и с cookie.
        $this->withHeader('Origin', config('app.frontend_url'));
        $this->withCredentials();
        // Отложенные действия (отправка писем после ответа) в тестах выполняются сразу.
        $this->withoutDefer();
        @file_put_contents($this->logFile(), '');
    }

    protected function tearDown(): void
    {
        // Ключи тестовых бюджетов уничтожаются, чтобы не копиться в локальном сервисе ключей.
        $keys = $this->realKeys();
        foreach (Budget::query()->pluck('id') as $id) {
            rescue(fn () => $keys->destroy($id), report: false);
        }
        parent::tearDown();
    }

    /** Переключает «браузер»: у каждого свои cookie. */
    protected function browser(string $name): static
    {
        $this->jars[$name] ??= [];
        $this->browser = $name;

        return $this;
    }

    /** @return array<string, string> */
    protected function cookies(): array
    {
        return $this->jars[$this->browser];
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null): TestResponse
    {
        // Как в настоящем запросе: пользователь и сессия берутся только из cookie.
        $this->app['auth']->forgetGuards();
        // У настоящего запроса и «текущий вход» свой: иначе строки сессий подписывались бы первым вошедшим.
        $this->app->forgetInstance('auth.driver');
        $this->app['session.store']->flush();
        // Хранилище сессий в тестах одно на все запросы: сбрасываем его память о прошлой сессии.
        $this->app['session.store']->setExists(false);

        $jar = $this->jars[$this->browser];
        if ($this->sendCsrfToken && isset($jar['XSRF-TOKEN'])) {
            $server['HTTP_X_XSRF_TOKEN'] = $jar['XSRF-TOKEN'];
        }

        $response = parent::call($method, $uri, $parameters, $jar, $files, $server, $content);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared() || $cookie->getValue() === null || $cookie->getValue() === '') {
                unset($this->jars[$this->browser][$cookie->getName()]);
            } else {
                $this->jars[$this->browser][$cookie->getName()] = $cookie->getValue();
            }
        }

        return $response;
    }

    protected function realKeys(): KeyService
    {
        return new OpenBaoKeyService(
            $this->app->make(Factory::class),
            (string) config('keys.url'),
            (string) config('keys.token_file'),
            (string) config('keys.mount'),
            (float) config('keys.timeout'),
        );
    }

    /** Делает сервис ключей недоступным: неверный адрес, короткое ожидание. */
    protected function breakKeyService(): void
    {
        $this->app->bind(KeyService::class, fn ($app) => new OpenBaoKeyService(
            $app->make(Factory::class),
            'http://keys:1',
            (string) config('keys.token_file'),
            (string) config('keys.mount'),
            0.5,
        ));
    }

    protected function restoreKeyService(): void
    {
        $this->app->bind(KeyService::class, fn () => $this->realKeys());
    }

    protected function logFile(): string
    {
        return storage_path('logs/laravel.log');
    }

    protected function registered(string $email): User
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $this->postJson('/api/register', ['email' => $email, 'password' => self::PASSWORD])->assertStatus(202);

        return User::query()->where('email', $email)->firstOrFail();
    }

    /** Ссылка подтверждения — такая же, как в письме. */
    protected function verificationUrl(User $user): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );
    }

    /** Владелец с подтверждённым адресом и созданным бюджетом: путь тот же, что у настоящего пользователя. */
    protected function verified(string $email): User
    {
        $user = $this->registered($email);
        $this->get($this->verificationUrl($user))->assertRedirect(config('app.frontend_url') . '/login?verified=ok');

        return $user->refresh();
    }

    protected function login(string $email, string $password = self::PASSWORD): TestResponse
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent();

        return $this->postJson('/api/login', ['email' => $email, 'password' => $password]);
    }
}

<?php

namespace Tests\Feature;

use App\Keys\KeyService;
use App\Keys\KeyServiceUnavailable;
use App\Models\Budget;
use App\Models\User;
use App\Vault\BudgetCipher;
use App\Vault\BudgetVault;
use App\Vault\IntegrityViolation;
use App\Vault\StateConflict;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * Проверки из docs/privacy.md: закрытость маршрутов, изоляция двух аккаунтов,
 * отсутствие открытых данных в базе и журнале, отказ при недоступном сервисе ключей.
 */
final class PrivacyTest extends TestCase
{
    /** Маршруты, открытые без входа. Любой другой обязан требовать вход. */
    private const array PUBLIC_ROUTES = [
        'POST api/register',
        'POST api/login',
        'POST api/forgot-password',
        'POST api/reset-password',
        'GET api/email/verify/{id}/{hash}',
        'GET sanctum/csrf-cookie',
        'GET up',
    ];

    /** Маршруты, доступные после входа до подтверждения email. Данных бюджета в них нет. */
    private const array ACCOUNT_ROUTES = [
        'GET api/me',
        'POST api/logout',
        'POST api/email/verification-notification',
        'PUT api/password',
        'DELETE api/account',
    ];

    /** @return list<array{string, Route}> */
    private function routes(): array
    {
        $routes = [];
        foreach (Router::getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = [$method . ' ' . $route->uri(), $route];
            }
        }

        return $routes;
    }

    public function testEveryRouteIsClassifiedAndBudgetRoutesRequireLoginAndVerifiedEmail(): void
    {
        $budgetRoutes = 0;
        foreach ($this->routes() as [$name, $route]) {
            $middleware = $route->gatherMiddleware();
            if (in_array($name, self::PUBLIC_ROUTES, true)) {
                continue;
            }
            self::assertContains('auth:sanctum', $middleware, $name . ' должен требовать вход');
            if (in_array($name, self::ACCOUNT_ROUTES, true)) {
                continue;
            }
            // Всё остальное — данные бюджета. Новый маршрут попадает сюда автоматически.
            self::assertStringStartsWith('api/budget', $route->uri(), $name . ' не отнесён ни к одной группе');
            self::assertContains('verified', $middleware, $name . ' должен требовать подтверждённый email');
            $budgetRoutes++;
        }
        self::assertGreaterThanOrEqual(12, $budgetRoutes);
        // Раздача файлов по HTTP выключена.
        self::assertEmpty(array_filter($this->routes(), fn (array $r) => str_starts_with($r[0], 'GET storage')));
    }

    public function testGuestAndUnverifiedAccountGetNoBudgetData(): void
    {
        $this->verified('owner@example.test');
        $this->browser('unverified')->registered('pending@example.test');
        $this->login('pending@example.test')->assertOk();

        foreach ($this->routes() as [$name, $route]) {
            if (!str_starts_with($route->uri(), 'api/budget')) {
                continue;
            }
            [$method] = explode(' ', $name);
            $uri = '/' . str_replace('{number}', '1', $route->uri());
            self::assertStringNotContainsString('{', $uri, 'в адресе остался незаполненный параметр');
            // Тело годится для любого маршрута: отказ должен прийти раньше разбора запроса.
            $body = [
                'stateVersion' => 1, 'timezone' => 'UTC', 'atmDenominations' => [500], 'nodes' => [],
                'form' => ['type' => 'initial', 'date' => '2026-12-22'], 'requestKey' => '11111111-1111-4111-8111-111111111111',
                'draft' => ['any' => 'thing'],
            ];

            $guest = $this->browser('guest');
            $guest->get('/sanctum/csrf-cookie');
            $response = $guest->json($method, $uri, $body);
            $response->assertStatus(401);
            self::assertSame(['message' => 'Unauthenticated.'], $response->json(), $name);

            $response = $this->browser('unverified')->json($method, $uri, $body);
            $response->assertStatus(403);
            self::assertSame(['message' => 'Your email address is not verified.'], $response->json(), $name);

            // Запрос не за данными, а «за страницей» (например, ссылка на файл): отказ тот же, без ошибки сервера.
            if ($method === 'GET') {
                $accept = 'text/html,application/xhtml+xml,*/*;q=0.8';
                $response = $this->browser('guest')->get($uri, ['Accept' => $accept]);
                $response->assertStatus(401);
                self::assertSame(['message' => 'Unauthenticated.'], $response->json(), $name);
                $response = $this->browser('unverified')->get($uri, ['Accept' => $accept]);
                $response->assertStatus(403);
                self::assertSame(['message' => 'Your email address is not verified.'], $response->json(), $name);
                // Адрес набран прямо в строке браузера: запрос пришёл не со страницы интерфейса,
                // и сессия к нему не применяется вовсе — даже вошедший получает отказ.
                $response = $this->browser('unverified')->call('GET', $uri, server: ['HTTP_ACCEPT' => $accept]);
                $response->assertStatus(401);
                self::assertSame(['message' => 'Unauthenticated.'], $response->json(), $name);
            }
        }
        self::assertSame(1, Budget::query()->count());
        self::assertSame(0, DB::table('documents')->count() + DB::table('drafts')->count());
        // Отказы — обычные ответы: ошибок сервера в журнале нет.
        self::assertSame('', (string) file_get_contents($this->logFile()));
    }

    public function testTwoAccountsSeeOnlyTheirOwnBudget(): void
    {
        $a = $this->browser('a')->verified('a@example.test');
        $this->login('a@example.test')->assertOk();
        $b = $this->browser('b')->verified('b@example.test');
        $this->login('b@example.test')->assertOk();

        $this->browser('a')->putJson('/api/budget/settings', [
            'stateVersion' => 1, 'timezone' => 'Asia/Vladivostok', 'atmDenominations' => [5000, 1000],
        ])->assertOk();

        // У второго аккаунта всё по-прежнему: настройки и версия по умолчанию.
        $this->browser('b')->getJson('/api/budget')->assertOk()
            ->assertJsonPath('stateVersion', 1)
            ->assertJsonPath('settings', ['timezone' => 'Europe/Moscow', 'atmDenominations' => [5000, 2000, 1000, 500, 200, 100]]);
        $this->browser('a')->getJson('/api/budget')->assertOk()
            ->assertJsonPath('stateVersion', 2)
            ->assertJsonPath('settings', ['timezone' => 'Asia/Vladivostok', 'atmDenominations' => [5000, 1000]]);

        // Чужой идентификатор в запросе ничего не меняет: бюджет определяется только сессией.
        $budgetA = Budget::query()->where('user_id', $a->id)->sole();
        $budgetB = Budget::query()->where('user_id', $b->id)->sole();
        $recordA = $budgetA->state;
        $this->browser('b')->putJson('/api/budget/settings?budget=' . $budgetA->id . '&user_id=' . $a->id, [
            'id' => $budgetA->id, 'budgetId' => $budgetA->id, 'user_id' => $a->id,
            'stateVersion' => 1, 'timezone' => 'UTC', 'atmDenominations' => [500],
        ])->assertOk();
        self::assertSame($recordA, $budgetA->refresh()->state);
        self::assertSame(2, $budgetB->refresh()->state_version);
        $this->browser('b')->getJson('/api/budget/' . $budgetA->id)->assertStatus(404);
    }

    public function testDatabaseRowsAndLogHoldNoReadableBudgetData(): void
    {
        $user = $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        // Приметные значения: если они найдутся в базе или журнале, данные лежат открыто.
        $this->putJson('/api/budget/settings', [
            'stateVersion' => 1, 'timezone' => 'Pacific/Chatham', 'atmDenominations' => [2000],
        ])->assertOk();
        // Ошибочные запросы тоже не должны оставлять данные в журнале.
        $this->putJson('/api/budget/settings', [
            'stateVersion' => 1, 'timezone' => 'Pacific/Chatham', 'atmDenominations' => [2000], 'note' => 'МЕТКА-48151623',
        ])->assertStatus(409);
        $this->putJson('/api/budget/settings', ['stateVersion' => 2, 'timezone' => 'МЕТКА-48151623'])->assertStatus(422);

        $budget = (array) DB::table('budgets')->where('user_id', $user->id)->sole();
        self::assertSame(
            ['id', 'user_id', 'wrapped_key', 'key_version', 'state_version', 'state', 'created_at', 'updated_at'],
            array_keys($budget),
        );
        $dump = '';
        foreach (['users', 'budgets', 'sessions', 'cache', 'password_reset_tokens'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $dump .= json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                foreach ((array) $row as $value) {
                    // Значение могло быть записано в base64: проверяем и раскодированный вид.
                    $decoded = is_string($value) ? base64_decode($value, true) : false;
                    $dump .= ($decoded === false ? '' : $decoded) . "\n";
                }
            }
        }
        $log = (string) file_get_contents($this->logFile());
        foreach (['Pacific/Chatham', 'Chatham', 'atmDenominations', 'timezone', 'settings', 'МЕТКА-48151623'] as $marker) {
            self::assertStringNotContainsString($marker, $dump, 'В базе найдено открытое значение: ' . $marker);
            self::assertStringNotContainsString($marker, $log, 'В журнале найдено значение: ' . $marker);
        }
        // Пароль и ключи тоже не попадают ни в журнал, ни в базу в открытом виде.
        self::assertStringNotContainsString(self::PASSWORD, $dump);
        self::assertStringNotContainsString(self::PASSWORD, $log);
        self::assertStringStartsWith('vault:v1:', $budget['wrapped_key']);
        // Размер записи не зависит от содержимого: он выровнен до блока.
        self::assertSame(0, (strlen((string) base64_decode($budget['state'], true)) - 1 - 24 - 16) % 4096);
    }

    public function testKeyServiceOutageRefusesAndWritesNothing(): void
    {
        $owner = $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $pending = $this->browser('pending')->registered('pending@example.test');
        $before = (array) DB::table('budgets')->where('user_id', $owner->id)->sole();

        $this->breakKeyService();

        $this->browser('default')->getJson('/api/budget')->assertStatus(503)->assertExactJson([
            'code' => 'keys_unavailable', 'message' => 'Данные временно недоступны. Попробуйте позже.',
        ]);
        $this->putJson('/api/budget/settings', ['stateVersion' => 1, 'timezone' => 'UTC', 'atmDenominations' => [500]])
            ->assertStatus(503);
        self::assertEquals($before, (array) DB::table('budgets')->where('user_id', $owner->id)->sole());

        // Подтверждение email при недоступном сервисе ключей не создаёт ни бюджета, ни отметки.
        $this->browser('pending')->get($this->verificationUrl($pending))
            ->assertRedirect(config('app.frontend_url') . '/login?verified=retry');
        self::assertNull($pending->refresh()->email_verified_at);
        self::assertSame(1, DB::table('budgets')->count());
        // Вход и профиль от сервиса ключей не зависят.
        $this->browser('default')->getJson('/api/me')->assertOk();

        // Отказ записан в журнал, но без данных запроса.
        $log = (string) file_get_contents($this->logFile());
        self::assertStringContainsString('Сервис ключей недоступен', $log);
        self::assertStringNotContainsString('atmDenominations', $log);
        self::assertStringNotContainsString(self::PASSWORD, $log);

        // После восстановления всё работает без ручных действий, данные прежние.
        $this->restoreKeyService();
        $this->browser('default')->getJson('/api/budget')->assertOk()->assertJsonPath('stateVersion', 1);
        $this->browser('pending')->get($this->verificationUrl($pending))
            ->assertRedirect(config('app.frontend_url') . '/login?verified=ok');
        self::assertSame(2, DB::table('budgets')->count());
    }

    public function testRecordCannotBeMovedBetweenBudgetsOrRolledBack(): void
    {
        $a = $this->browser('a')->verified('a@example.test');
        $b = $this->browser('b')->verified('b@example.test');
        $vault = $this->app->make(BudgetVault::class);
        $rowA = DB::table('budgets')->where('user_id', $a->id)->sole();
        $rowB = DB::table('budgets')->where('user_id', $b->id)->sole();

        // Запись бюджета А целиком подложена бюджету Б вместе с обёрнутым ключом.
        DB::table('budgets')->where('id', $rowB->id)->update(['state' => $rowA->state, 'wrapped_key' => $rowA->wrapped_key]);
        try {
            $vault->open($b);
            self::fail('Чужая запись открылась');
        } catch (KeyServiceUnavailable) {
            // Сервис ключей отказался разворачивать ключ другого бюджета.
            self::addToAssertionCount(1);
        }
        // Подложен только шифртекст: свой ключ к чужой записи не подходит.
        DB::table('budgets')->where('id', $rowB->id)->update(['wrapped_key' => $rowB->wrapped_key]);
        $this->assertIntegrityViolation(fn () => $vault->open($b));
        DB::table('budgets')->where('id', $rowB->id)->update(['state' => $rowB->state]);
        self::assertSame(1, $vault->open($b)->stateVersion);

        // Откат: старая запись возвращена на место после изменения.
        $open = $vault->open($a);
        $vault->save($open, ['schema' => 1, 'settings' => ['timezone' => 'UTC', 'atmDenominations' => [500]]]);
        DB::table('budgets')->where('id', $rowA->id)->update(['state' => $rowA->state]);
        $this->assertIntegrityViolation(fn () => $vault->open($a));

        // Повреждение одного байта.
        $current = DB::table('budgets')->where('user_id', $b->id)->value('state');
        $raw = base64_decode($current, true);
        $raw[100] = chr(ord($raw[100]) ^ 1);
        DB::table('budgets')->where('id', $rowB->id)->update(['state' => base64_encode($raw)]);
        $this->assertIntegrityViolation(fn () => $vault->open($b));
        $this->browser('b')->login('b@example.test')->assertOk();
        $this->getJson('/api/budget')->assertStatus(500)->assertJsonPath('code', 'integrity');
    }

    public function testRecordIsBoundToItsBudgetEvenIfKeysWereShared(): void
    {
        // Худший случай: сервис ключей разворачивает любой ключ для любого бюджета.
        // Запись всё равно не должна открыться в чужом бюджете — она привязана к своему.
        $permissive = new class implements KeyService {
            public function createKey(string $budgetId): void
            {
            }

            public function wrap(string $budgetId, #[\SensitiveParameter] string $dataKey): string
            {
                return base64_encode($dataKey);
            }

            public function unwrap(string $budgetId, string $wrappedKey): string
            {
                return (string) base64_decode($wrappedKey, true);
            }

            public function rotate(string $budgetId): void
            {
            }

            public function rewrap(string $budgetId, string $wrappedKey): string
            {
                return $wrappedKey;
            }

            public function has(string $budgetId): bool
            {
                return true;
            }

            public function destroy(string $budgetId): void
            {
            }
        };
        $vault = new BudgetVault($permissive, new BudgetCipher());
        $a = User::create(['email' => 'a@example.test', 'password' => self::PASSWORD]);
        $b = User::create(['email' => 'b@example.test', 'password' => self::PASSWORD]);
        $rowA = $vault->create($a);
        $rowB = $vault->create($b);
        self::assertSame(1, $vault->open($b)->stateVersion);

        DB::table('budgets')->where('id', $rowB->id)->update(['state' => $rowA->state, 'wrapped_key' => $rowA->wrapped_key]);

        $this->assertIntegrityViolation(fn () => $vault->open($b));
    }

    public function testAtmNotesOfABudgetCreatedBeforeSmallNotesAreCarriedOver(): void
    {
        $user = $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $vault = app(BudgetVault::class);
        $stored = fn (int $schema, array $notes): array => ['schema' => $schema, 'settings' => ['timezone' => 'UTC', 'atmDenominations' => $notes]];
        $shown = fn (): array => $this->getJson('/api/budget')->assertOk()->json('settings.atmDenominations');

        // Бюджет записан до купюр 200 и 100 ₽, банкомат выдавал все прежние номиналы: «все» остаётся «всеми».
        $vault->save($vault->open($user), $stored(2, [5000, 2000, 1000, 500]));
        self::assertSame([5000, 2000, 1000, 500, 200, 100], $shown());
        // Список, который владелец сократил сам, не меняется.
        $vault->save($vault->open($user), $stored(2, [5000, 1000]));
        self::assertSame([5000, 1000], $shown());
        // Бюджет новой схемы: владелец сам убрал мелкие купюры, их не возвращают.
        $vault->save($vault->open($user), $stored(3, [5000, 2000, 1000, 500]));
        self::assertSame([5000, 2000, 1000, 500], $shown());

        // После первой же записи бюджет хранится в новой схеме и с новым списком.
        $vault->save($vault->open($user), $stored(2, [5000, 2000, 1000, 500]));
        $version = $this->getJson('/api/budget')->json('stateVersion');
        $this->putJson('/api/budget/tree', ['stateVersion' => $version, 'mainEnvelopeId' => null, 'nodes' => []])->assertOk();
        $state = $vault->open($user)->state;
        self::assertSame(3, $state['schema']);
        self::assertSame([5000, 2000, 1000, 500, 200, 100], $state['settings']['atmDenominations']);

        // Все шесть номиналов можно сохранить и в настройках, в любом порядке.
        $this->putJson('/api/budget/settings', [
            'stateVersion' => $version + 1, 'timezone' => 'UTC', 'atmDenominations' => [100, 500, 5000, 200, 2000, 1000],
        ])->assertOk()->assertJsonPath('settings.atmDenominations', [5000, 2000, 1000, 500, 200, 100]);
    }

    public function testSecondTabCannotOverwriteNewerState(): void
    {
        $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $first = ['stateVersion' => 1, 'timezone' => 'Asia/Omsk', 'atmDenominations' => [5000]];

        $this->putJson('/api/budget/settings', $first)->assertOk()->assertJsonPath('stateVersion', 2);
        // Вторая вкладка отправляет изменение со старой версией.
        $this->putJson('/api/budget/settings', ['stateVersion' => 1, 'timezone' => 'UTC', 'atmDenominations' => [500]])
            ->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->getJson('/api/budget')->assertOk()->assertJsonPath('settings.timezone', 'Asia/Omsk');
        $this->putJson('/api/budget/settings', ['stateVersion' => 2, 'timezone' => 'Mars/Olympus', 'atmDenominations' => []])
            ->assertStatus(422)
            ->assertJsonPath('errors.timezone.0', 'Выберите часовой пояс из списка.')
            ->assertJsonPath('errors.atmDenominations.0', 'Заполните поле «Купюры банкомата».');
        // Купюры 50 ₽ в подборе нет, повторы и лишние значения отклоняются.
        foreach ([[5000, 50], [200, 200], [5000, 2000, 1000, 500, 200, 100, 10]] as $rejected) {
            $this->putJson('/api/budget/settings', ['stateVersion' => 2, 'timezone' => 'UTC', 'atmDenominations' => $rejected])
                ->assertStatus(422);
        }
        $this->getJson('/api/budget')->assertOk()->assertJsonPath('stateVersion', 2);
        // Купюры 200 и 100 ₽ выбрать можно; сервер хранит список от крупных к мелким.
        $this->putJson('/api/budget/settings', ['stateVersion' => 2, 'timezone' => 'Asia/Omsk', 'atmDenominations' => [100, 5000, 200]])
            ->assertOk()->assertJsonPath('settings.atmDenominations', [5000, 200, 100]);
        self::assertSame('', (string) file_get_contents($this->logFile()));

        // Та же гонка на уровне хранилища: два чтения одной версии, сохраняется только первое.
        $vault = $this->app->make(BudgetVault::class);
        $user = User::query()->sole();
        $one = $vault->open($user);
        $two = $vault->open($user);
        $vault->save($one, $one->state);
        try {
            $vault->save($two, $two->state);
            self::fail('Устаревшее состояние сохранилось');
        } catch (StateConflict) {
            // Версия 3 — после сохранения купюр выше, версия 4 — после первой из двух записей.
            self::assertSame(4, Budget::query()->sole()->state_version);
        }
    }

    public function testBudgetKeyIsUniquePerBudgetAndNeverStoredOpenly(): void
    {
        $a = $this->browser('a')->verified('a@example.test');
        $b = $this->browser('b')->verified('b@example.test');
        $rowA = Budget::query()->where('user_id', $a->id)->sole();
        $rowB = Budget::query()->where('user_id', $b->id)->sole();
        $keys = $this->realKeys();

        $keyA = $keys->unwrap($rowA->id, $rowA->wrapped_key);
        $keyB = $keys->unwrap($rowB->id, $rowB->wrapped_key);
        self::assertSame(32, strlen($keyA));
        self::assertNotSame($keyA, $keyB);
        foreach ([$rowA, $rowB] as $row) {
            self::assertStringNotContainsString(base64_encode($keyA), json_encode($row->getAttributes()));
        }

        // Смена версии ключа бюджета: старая обёртка читается, новая отличается, данные те же.
        $keys->rotate($rowA->id);
        $rewrapped = $keys->rewrap($rowA->id, $rowA->wrapped_key);
        self::assertStringStartsWith('vault:v2:', $rewrapped);
        self::assertSame($keyA, $keys->unwrap($rowA->id, $rewrapped));

        // Уничтожение ключа делает запись нечитаемой навсегда, даже при целой строке в базе.
        $keys->destroy($rowB->id);
        try {
            $this->app->make(BudgetVault::class)->open($b);
            self::fail('Бюджет открылся после уничтожения ключа');
        } catch (KeyServiceUnavailable) {
            self::addToAssertionCount(1);
        }
        // Общий ключ приложения к данным бюджета не подходит.
        $appKey = base64_decode(substr((string) config('app.key'), 7));
        $this->assertIntegrityViolation(fn () => (new BudgetCipher())->decrypt($appKey, $rowA->state, 'budget-plan|' . $rowA->id . '|state|1|1'));
    }

    public function testDatabaseErrorIsLoggedWithoutValues(): void
    {
        try {
            // Вложенная транзакция: ошибка не должна оборвать транзакцию самого теста.
            DB::transaction(fn () => DB::table('users')->insert([
                'id' => 'МЕТКА-48151623', 'email' => 'leak@example.test', 'password' => 'secret-value-162342',
            ]));
            self::fail('Ожидалась ошибка базы данных');
        } catch (QueryException $exception) {
            report($exception);
        }

        $log = (string) file_get_contents($this->logFile());
        self::assertStringContainsString('Ошибка базы данных', $log);
        foreach (['МЕТКА-48151623', 'leak@example.test', 'secret-value-162342'] as $marker) {
            self::assertStringNotContainsString($marker, $log);
        }
    }

    public function testRuntimeSettingsThatProtectData(): void
    {
        // Режим отладки показывает данные запроса в ответе об ошибке.
        self::assertFalse(config('app.debug'));
        // Аргументы функций не попадают в трассировку исключений.
        self::assertSame('1', ini_get('zend.exception_ignore_args'));
        self::assertFalse(filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOL));
        self::assertTrue(config('session.encrypt'));
        self::assertTrue(config('session.http_only'));
        self::assertSame('lax', config('session.same_site'));
        self::assertSame('sync', config('queue.default'));
        self::assertTrue(config('cors.supports_credentials'));
        self::assertSame([config('app.frontend_url')], config('cors.allowed_origins'));
        self::assertFalse(config('filesystems.disks.local.serve'));

        $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        foreach ([$this->getJson('/api/budget'), $this->getJson('/api/me'), $this->getJson('/api/nothing-here')] as $response) {
            $response->assertHeader('Cache-Control', 'no-store, private');
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Referrer-Policy', 'no-referrer');
        }
        // Ответ об ошибке не раскрывает устройство сервера.
        $this->getJson('/api/nothing-here')->assertStatus(404)->assertJsonMissingPath('exception')->assertJsonMissingPath('trace');
    }

    private function assertIntegrityViolation(callable $action): void
    {
        try {
            $action();
            self::fail('Ожидался отказ проверки целостности');
        } catch (IntegrityViolation) {
            self::addToAssertionCount(1);
        }
    }
}

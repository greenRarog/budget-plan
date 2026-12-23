<?php

namespace Tests\Feature;

use App\Account\DeletionLedger;
use App\Keys\KeyServiceUnavailable;
use App\Keys\OpenBaoKeyService;
use App\Models\Budget;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Удаление аккаунта и его следы (R02, проверка 5 из docs/privacy.md): сессии прекращены,
 * данных и ключа нет, повторная регистрация ничего старого не открывает, восстановленная
 * копия базы не возвращает удалённое. Все адреса, названия и суммы вымышлены.
 */
final class DeletionTest extends TestCase
{
    use BuildsBudget;
    use ThreeSheetBudget;

    private const array MARKS = ['owner@example.test', 'example.test', 'Продукты', 'Накопления', 'Отпуск', 'Сейф', 'Подработка', '28040', '28 040'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-06-15 12:00:00');
        @unlink($this->ledgerFile());
    }

    protected function tearDown(): void
    {
        @unlink($this->ledgerFile());
        parent::tearDown();
    }

    private function ledgerFile(): string
    {
        return (string) config('deletions.ledger');
    }

    /** @return list<array{deletedAt: string, userId: string, budgetId: ?string}> */
    private function ledger(): array
    {
        return $this->app->make(DeletionLedger::class)->entries();
    }

    private function deleteAccount(string $password = self::PASSWORD): \Illuminate\Testing\TestResponse
    {
        return $this->deleteJson('/api/account', ['current_password' => $password]);
    }

    /** Второй владелец со своим бюджетом в отдельном браузере. Возвращает его бюджет, как он его видит. */
    private function neighbour(): array
    {
        $this->browser('neighbour');
        $this->verified('neighbour@example.test');
        $this->login('neighbour@example.test')->assertOk();
        $this->putJson('/api/budget/tree', [
            'stateVersion' => 1,
            'mainEnvelopeId' => 'main',
            'nodes' => [self::envelope('main', 'Соседский счёт'), self::envelope('garden', 'Сад')],
        ])->assertOk();
        $this->commit($this->form('initial', [], [self::row('main', bank: '7000'), self::row('garden', cash: '1500')], '2027-04-02'))
            ->assertStatus(201);
        $budget = $this->budget();
        $this->browser('default');

        return $budget;
    }

    /** @return array<string, list<array<string, mixed>>> копия всех строк с данными аккаунтов и бюджетов */
    private static function copyOfDatabase(): array
    {
        $rows = static fn (string $table, string $order): array => DB::table($table)->orderBy($order)->get()
            ->map(static fn (object $row): array => (array) $row)->all();

        return [
            'users' => $rows('users', 'id'),
            'budgets' => $rows('budgets', 'id'),
            'documents' => DB::table('documents')->orderBy('budget_id')->orderBy('number')->get()
                ->map(static fn (object $row): array => (array) $row)->all(),
            'drafts' => $rows('drafts', 'budget_id'),
        ];
    }

    /** Восстановление копии: текущие строки заменяются строками копии. */
    private static function restoreDatabase(array $copy): void
    {
        DB::statement('TRUNCATE users, budgets, documents, drafts, sessions, password_reset_tokens CASCADE');
        foreach (['users', 'budgets', 'documents', 'drafts'] as $table) {
            foreach ($copy[$table] as $row) {
                DB::table($table)->insert($row);
            }
        }
    }

    public function testDeletionNeedsThePasswordAndRemovesEverything(): void
    {
        $neighbour = $this->neighbour();
        $this->threeSheets();
        $this->putJson('/api/budget/draft', ['draft' => ['note' => 'Продукты на неделю']])->assertOk();
        $owner = User::query()->where('email', 'owner@example.test')->sole();
        $budgetId = Budget::query()->where('user_id', $owner->id)->sole()->id;
        // Вторая сессия на другом устройстве и неиспользованная ссылка смены пароля.
        $this->browser('phone')->login('owner@example.test')->assertOk();
        $this->browser('default');
        Notification::fake();
        $this->postJson('/api/forgot-password', ['email' => 'owner@example.test'])->assertStatus(202);
        $resetToken = null;
        Notification::assertSentTo($owner, ResetPassword::class, function (ResetPassword $notification) use (&$resetToken): bool {
            $resetToken = $notification->token;

            return true;
        });
        self::assertSame(2, DB::table('sessions')->where('user_id', $owner->id)->count());
        self::assertSame(1, DB::table('password_reset_tokens')->where('email', 'owner@example.test')->count());
        @file_put_contents($this->logFile(), '');

        // Без пароля, с чужим паролем и без метки защиты от подделки ничего не удаляется.
        $this->deleteJson('/api/account', [])->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->deleteAccount('not the current one')->assertStatus(422)
            ->assertJsonPath('errors.current_password.0', 'Текущий пароль указан неверно.');
        $this->sendCsrfToken = false;
        $this->deleteAccount()->assertStatus(419);
        $this->sendCsrfToken = true;
        self::assertSame(3, DB::table('documents')->where('budget_id', $budgetId)->count());
        self::assertSame([], $this->ledger());
        self::assertTrue($this->realKeys()->has($budgetId));
        $this->getJson('/api/budget')->assertOk();

        $this->deleteAccount()->assertOk()->assertExactJson(['message' => 'Аккаунт и все его данные удалены.']);

        // Ни одной строки владельца: аккаунт, бюджет, листы, черновик, сессии, ссылка смены пароля.
        self::assertSame(0, DB::table('users')->where('id', $owner->id)->count());
        self::assertSame(0, DB::table('users')->where('email', 'owner@example.test')->count());
        self::assertSame(0, DB::table('budgets')->where('id', $budgetId)->count());
        self::assertSame(0, DB::table('documents')->where('budget_id', $budgetId)->count());
        self::assertSame(0, DB::table('drafts')->where('budget_id', $budgetId)->count());
        self::assertSame(0, DB::table('sessions')->where('user_id', $owner->id)->count());
        // Подписанные сессии остались только у соседа: новая пустая сессия этого браузера ничьим номером не помечена.
        $neighbourId = User::query()->where('email', 'neighbour@example.test')->sole()->id;
        self::assertSame([$neighbourId], DB::table('sessions')->whereNotNull('user_id')->distinct()->pluck('user_id')->all());
        self::assertSame(0, DB::table('password_reset_tokens')->where('email', 'owner@example.test')->count());
        // Ключ бюджета уничтожен: копия базы с этими записями ничего не откроет.
        self::assertFalse($this->realKeys()->has($budgetId));

        // Все сессии прекращены, прежний пароль и прежняя ссылка смены пароля не действуют.
        $this->getJson('/api/me')->assertStatus(401);
        $this->getJson('/api/budget')->assertStatus(401);
        $this->browser('phone')->getJson('/api/budget')->assertStatus(401);
        $this->browser('phone')->get('/api/budget/documents/3/pdf')->assertStatus(401);
        $this->browser('default');
        $this->login('owner@example.test')->assertStatus(422);
        $this->postJson('/api/reset-password', ['token' => $resetToken, 'email' => 'owner@example.test', 'password' => 'brand new password'])
            ->assertStatus(422);

        // В журнале удалений одна строка: время и два случайных идентификатора. Ни почты, ни названий.
        $entries = $this->ledger();
        self::assertCount(1, $entries);
        self::assertSame(['deletedAt' => '2027-06-15T12:00:00Z', 'userId' => $owner->id, 'budgetId' => $budgetId], [
            'deletedAt' => $entries[0]['deletedAt'], 'userId' => $entries[0]['userId'], 'budgetId' => $entries[0]['budgetId'],
        ]);
        $ledgerText = (string) file_get_contents($this->ledgerFile());
        $logText = (string) file_get_contents($this->logFile());
        foreach (self::MARKS as $mark) {
            self::assertStringNotContainsString($mark, $ledgerText);
            self::assertStringNotContainsString($mark, $logText);
        }
        self::assertSame(0600, fileperms($this->ledgerFile()) & 0777);

        // Сосед ничего не заметил.
        self::assertSame($neighbour, $this->browser('neighbour')->budget());
        self::assertSame(1, DB::table('documents')->count());
    }

    public function testRegisteringAgainWithTheSameAddressOpensNothingOld(): void
    {
        $this->threeSheets();
        $old = User::query()->where('email', 'owner@example.test')->sole();
        $oldBudgetId = Budget::query()->where('user_id', $old->id)->sole()->id;
        $oldLink = $this->verificationUrl($old);
        $this->deleteAccount()->assertOk();

        // Прежняя ссылка подтверждения никого не подтверждает и ничего не создаёт.
        $this->get($oldLink)->assertRedirect(config('app.frontend_url') . '/login?verified=expired');
        self::assertSame(0, DB::table('users')->count());

        $new = $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $newBudgetId = Budget::query()->where('user_id', $new->id)->sole()->id;
        self::assertNotSame($old->id, $new->id);
        self::assertNotSame($oldBudgetId, $newBudgetId);
        self::assertTrue($this->realKeys()->has($newBudgetId));
        self::assertFalse($this->realKeys()->has($oldBudgetId));

        // Новый бюджет пуст: ни конвертов, ни листов, ни черновика, ни отчётов.
        $budget = $this->budget();
        self::assertSame([], $budget['tree']);
        self::assertSame(0, $budget['documents']['count']);
        self::assertSame(1, $budget['stateVersion']);
        $this->getJson('/api/budget/documents')->assertOk()->assertExactJson(['documents' => []]);
        $this->getJson('/api/budget/documents/1')->assertStatus(404);
        $this->get('/api/budget/documents/1/pdf')->assertStatus(404);
        $this->getJson('/api/budget/draft')->assertOk()->assertExactJson(['draft' => null]);
        self::assertSame([], $this->digest('all')['sources']);
    }

    public function testDeletionIsRefusedWhileKeyServiceIsDownAndNothingIsLost(): void
    {
        $this->threeSheets();
        $before = $this->budget();
        $rows = self::copyOfDatabase();
        $this->breakKeyService();

        $this->deleteAccount()->assertStatus(503)->assertJsonPath('code', 'keys_unavailable');

        // Без сервиса ключей нельзя уничтожить ключ, значит нельзя и обещать удаление: не тронуто ничего.
        self::assertSame($rows, self::copyOfDatabase());
        self::assertSame([], $this->ledger());
        $this->restoreKeyService();
        self::assertSame($before, $this->budget());
        $this->deleteAccount()->assertOk();
        self::assertSame(0, DB::table('users')->count());
    }

    public function testAccountWithoutConfirmedAddressCanBeDeleted(): void
    {
        $user = $this->registered('new@example.test');
        $this->login('new@example.test')->assertOk();

        $this->deleteAccount()->assertOk();

        self::assertSame(0, DB::table('users')->count());
        self::assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $entries = $this->ledger();
        self::assertCount(1, $entries);
        self::assertSame($user->id, $entries[0]['userId']);
        self::assertNull($entries[0]['budgetId']);
        $this->getJson('/api/me')->assertStatus(401);
    }

    public function testGuestCannotDeleteAnythingAndPasswordAttemptsAreLimited(): void
    {
        $this->threeSheets();
        $this->browser('guest')->get('/sanctum/csrf-cookie')->assertNoContent();
        $this->deleteJson('/api/account', ['current_password' => self::PASSWORD])->assertStatus(401);
        self::assertSame(1, DB::table('users')->count());

        $this->browser('default');
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->deleteAccount('wrong password ' . $attempt)->assertStatus(422);
        }
        // Шестая попытка за минуту отклоняется даже с верным паролем.
        $this->deleteAccount()->assertStatus(429);
        self::assertSame(1, DB::table('users')->count());
        self::assertSame([], $this->ledger());
    }

    public function testInterruptedDeletionIsFinishedByRepeatingIt(): void
    {
        $this->threeSheets();
        $owner = User::query()->sole();
        $budgetId = Budget::query()->sole()->id;
        // Сбой сразу после уничтожения ключа: строки в базе остались, читать их уже нечем.
        $this->realKeys()->destroy($budgetId);
        @file_put_contents($this->logFile(), '');

        $response = $this->getJson('/api/budget')->assertStatus(503);
        foreach (self::MARKS as $mark) {
            self::assertStringNotContainsString($mark, (string) $response->getContent());
        }
        // Владелец повторяет удаление, и оно проходит до конца.
        $this->deleteAccount()->assertOk();
        self::assertSame(0, DB::table('users')->count());
        self::assertSame(0, DB::table('documents')->count());
        self::assertSame([['userId' => $owner->id, 'budgetId' => $budgetId]], array_map(
            static fn (array $entry): array => ['userId' => $entry['userId'], 'budgetId' => $entry['budgetId']],
            $this->ledger(),
        ));
    }

    public function testRestoredCopyDoesNotBringTheDeletedAccountBack(): void
    {
        $neighbour = $this->neighbour();
        $this->threeSheets();
        $this->putJson('/api/budget/draft', ['draft' => ['note' => 'Продукты на неделю']])->assertOk();
        $owner = User::query()->where('email', 'owner@example.test')->sole();
        $budgetId = Budget::query()->where('user_id', $owner->id)->sole()->id;

        // Копия базы снята, пока аккаунт ещё существует. Потом владелец удаляет аккаунт.
        $copy = self::copyOfDatabase();
        $this->deleteAccount()->assertOk();

        // Копию восстановили: строки удалённого аккаунта снова в базе.
        self::restoreDatabase($copy);
        self::assertSame(3, DB::table('documents')->where('budget_id', $budgetId)->count());

        // Даже до применения журнала данных не видно: ключ бюджета уничтожен.
        $this->login('owner@example.test')->assertOk();
        foreach (['/api/budget', '/api/budget/documents', '/api/budget/documents/3', '/api/budget/digest?kind=all', '/api/budget/draft'] as $url) {
            $response = $this->getJson($url)->assertStatus(503)->assertJsonPath('code', 'keys_unavailable');
            foreach (self::MARKS as $mark) {
                self::assertStringNotContainsString($mark, (string) $response->getContent());
            }
        }
        $this->get('/api/budget/documents/3/pdf')->assertStatus(503);

        // Проверка после восстановления называет бюджет без ключа и завершается отказом.
        self::assertSame(1, Artisan::call('budgets:verify'));
        $report = Artisan::output();
        self::assertStringContainsString('Прочитано без ошибок: бюджетов 1, листов 1.', $report);
        self::assertStringContainsString('Ключ уничтожен, бюджет не читается: ' . $budgetId, $report);

        // Журнал удалений повторяет удаление.
        self::assertSame(0, Artisan::call('deletions:apply'));
        self::assertStringContainsString(
            'Записей в журнале: 1. Возвращённых аккаунтов удалено: 1. Возвращённых ключей уничтожено: 0.',
            Artisan::output(),
        );
        self::assertSame(0, DB::table('users')->where('id', $owner->id)->count());
        self::assertSame(0, DB::table('budgets')->where('id', $budgetId)->count());
        self::assertSame(0, DB::table('documents')->where('budget_id', $budgetId)->count());
        self::assertSame(0, DB::table('drafts')->where('budget_id', $budgetId)->count());
        $this->getJson('/api/me')->assertStatus(401);
        $this->login('owner@example.test')->assertStatus(422);

        // Остальные бюджеты читаются целиком, сосед видит то же, что до копии.
        self::assertSame(0, Artisan::call('budgets:verify'));
        self::assertStringContainsString('Прочитано без ошибок: бюджетов 1, листов 1.', Artisan::output());
        $this->browser('neighbour')->login('neighbour@example.test')->assertOk();
        self::assertSame($neighbour, $this->budget());

        // Повторное применение журнала ничего не меняет.
        self::assertSame(0, Artisan::call('deletions:apply'));
        self::assertStringContainsString('Возвращённых аккаунтов удалено: 0. Возвращённых ключей уничтожено: 0.', Artisan::output());
        self::assertSame(1, DB::table('users')->count());
        // В выводе команд нет ни почты, ни названий.
        foreach (self::MARKS as $mark) {
            self::assertStringNotContainsString($mark, $report);
        }
    }

    public function testKeyReturnedByARestoredKeyServiceIsDestroyedAgain(): void
    {
        $this->threeSheets();
        $budgetId = Budget::query()->sole()->id;
        $copy = self::copyOfDatabase();
        $this->deleteAccount()->assertOk();

        // Восстановили и базу, и сервис ключей: у удалённого бюджета снова есть ключ.
        self::restoreDatabase($copy);
        $this->realKeys()->createKey($budgetId);
        self::assertTrue($this->realKeys()->has($budgetId));

        self::assertSame(0, Artisan::call('deletions:apply'));
        self::assertStringContainsString('Возвращённых аккаунтов удалено: 1. Возвращённых ключей уничтожено: 1.', Artisan::output());
        self::assertFalse($this->realKeys()->has($budgetId));
        self::assertSame(0, DB::table('users')->count());
        self::assertSame(0, DB::table('documents')->count());
    }

    public function testReplayStopsOnADamagedLedgerAndWhenKeyServiceIsDown(): void
    {
        $this->threeSheets();
        $copy = self::copyOfDatabase();
        $this->deleteAccount()->assertOk();
        self::restoreDatabase($copy);

        // Сервис ключей недоступен: удаление не притворяется выполненным.
        $this->breakKeyService();
        self::assertSame(1, Artisan::call('deletions:apply'));
        self::assertStringContainsString('Сервис ключей недоступен', Artisan::output());
        self::assertSame(1, DB::table('users')->count());
        $this->restoreKeyService();

        // Повреждённая строка журнала — отказ, а не молчаливый пропуск удаления.
        file_put_contents($this->ledgerFile(), "не запись\n", FILE_APPEND);
        self::assertSame(1, Artisan::call('deletions:apply'));
        self::assertStringContainsString('Журнал удалений повреждён: строка 2.', Artisan::output());
        self::assertSame(1, DB::table('users')->count());
    }

    public function testMissingKeyIsNotConfusedWithAnUnreachableOrMisconfiguredKeyService(): void
    {
        $this->threeSheets();
        $budgetId = Budget::query()->sole()->id;
        $service = fn (string $url, string $mount): OpenBaoKeyService => new OpenBaoKeyService(
            $this->app->make(Factory::class),
            $url,
            (string) config('keys.token_file'),
            $mount,
            0.5,
        );
        self::assertTrue($this->realKeys()->has($budgetId));
        self::assertFalse($this->realKeys()->has('00000000-0000-4000-8000-000000000000'));

        // Неверный адрес или чужое хранилище ключей — это отказ, а не «ключ уже уничтожен»:
        // иначе удаление сообщило бы об успехе, оставив ключ на месте.
        foreach ([$service('http://keys:1', (string) config('keys.mount')), $service((string) config('keys.url'), 'no-such-mount')] as $broken) {
            foreach (['has', 'destroy'] as $operation) {
                try {
                    $broken->{$operation}($budgetId);
                    self::fail('Сервис ключей с неверной настройкой не отказал: ' . $operation);
                } catch (KeyServiceUnavailable) {
                    self::addToAssertionCount(1);
                }
            }
        }
        self::assertTrue($this->realKeys()->has($budgetId));
        $this->getJson('/api/budget')->assertOk();
    }

    public function testDeletionFailsEarlyWhenTheLedgerCannotBeWritten(): void
    {
        $this->threeSheets();
        $budgetId = Budget::query()->sole()->id;
        // На месте журнала каталог: записать в него строку нельзя.
        mkdir($this->ledgerFile());
        try {
            $this->deleteAccount()->assertStatus(500);
        } finally {
            rmdir($this->ledgerFile());
        }
        // Удаление не начато: ключ цел, бюджет читается.
        self::assertTrue($this->realKeys()->has($budgetId));
        $this->getJson('/api/budget')->assertOk();
        self::assertSame(3, DB::table('documents')->count());
    }

    public function testAllSessionsAndResetLinksCanBeEndedAfterARestore(): void
    {
        $this->threeSheets();
        $owner = User::query()->sole();
        $this->browser('phone')->login('owner@example.test')->assertOk();
        $this->browser('default');
        Notification::fake();
        $this->postJson('/api/forgot-password', ['email' => 'owner@example.test'])->assertStatus(202);
        $token = null;
        Notification::assertSentTo($owner, ResetPassword::class, function (ResetPassword $notification) use (&$token): bool {
            $token = $notification->token;

            return true;
        });

        self::assertSame(0, Artisan::call('sessions:end-all'));
        $output = Artisan::output();
        self::assertStringContainsString('Сессий завершено: 2. Ссылок смены пароля отменено: 1.', $output);
        self::assertStringNotContainsString('example.test', $output);

        $this->getJson('/api/budget')->assertStatus(401);
        $this->browser('phone')->getJson('/api/budget')->assertStatus(401);
        $this->browser('default')->get('/sanctum/csrf-cookie')->assertNoContent();
        $this->postJson('/api/reset-password', ['token' => $token, 'email' => 'owner@example.test', 'password' => 'brand new password'])
            ->assertStatus(422);
        // Бюджет на месте: владелец входит заново и видит свои листы.
        $this->login('owner@example.test')->assertOk();
        self::assertSame(3, $this->budget()['documents']['count']);
    }

    public function testAccountsThatNeverConfirmedTheAddressArePruned(): void
    {
        $stale = $this->browser('stale')->registered('stale@example.test');
        $this->browser('stale')->login('stale@example.test')->assertOk();
        $confirmed = $this->browser('confirmed')->verified('confirmed@example.test');
        // Два случая, которых при обычной работе не бывает; уборка всё равно обязана их не тронуть:
        // подтверждённый аккаунт без бюджета и неподтверждённый с бюджетом.
        $odd = User::create(['email' => 'odd@example.test', 'password' => self::PASSWORD]);
        $odd->forceFill(['email_verified_at' => now()])->save();
        $kept = User::create(['email' => 'kept@example.test', 'password' => self::PASSWORD]);
        DB::table('budgets')->where('user_id', $confirmed->id)->update(['user_id' => $kept->id]);
        $this->travel(8)->days();
        $fresh = $this->browser('fresh')->registered('fresh@example.test');
        $this->travel(1)->hours();

        self::assertSame(1, Artisan::call('accounts:prune-unverified', ['--days' => 0]));
        self::assertSame(5, DB::table('users')->count());

        self::assertSame(0, Artisan::call('accounts:prune-unverified'));
        $output = Artisan::output();
        self::assertStringContainsString('Удалено неподтверждённых аккаунтов: 1.', $output);
        self::assertStringNotContainsString('example.test', $output);
        self::assertSame(0, DB::table('users')->where('id', $stale->id)->count());
        self::assertSame(0, DB::table('sessions')->where('user_id', $stale->id)->count());
        // Подтверждённые аккаунты, аккаунт с бюджетом и недавняя регистрация остаются.
        self::assertSame(
            [$confirmed->id, $fresh->id, $kept->id, $odd->id],
            DB::table('users')->orderBy('email')->pluck('id')->all(),
        );
        self::assertSame(1, DB::table('budgets')->where('user_id', $kept->id)->count());
    }
}

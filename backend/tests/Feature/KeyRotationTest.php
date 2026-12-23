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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Смена ключей (проверка 4 из docs/privacy.md, F31): после смены всё читается, содержимое
 * записей прежнее, неизменяемость листов не ослаблена. Все названия и суммы вымышлены.
 */
final class KeyRotationTest extends TestCase
{
    use BuildsBudget;
    use ThreeSheetBudget;

    private const array MARKS = ['example.test', 'Продукты', 'Накопления', 'Отпуск', 'Сейф', '28200', '28 200'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-06-15 12:00:00');
    }

    /** Три листа и незаконченный четвёртый. */
    private function budgetWithDraft(): Budget
    {
        $this->threeSheets();
        $this->putJson('/api/budget/draft', ['draft' => ['note' => 'Продукты на неделю']])->assertOk();

        return Budget::query()->where('user_id', User::query()->where('email', 'owner@example.test')->sole()->id)->sole();
    }

    /** Всё, что владелец видит в своём бюджете. */
    private function everythingTheOwnerSees(): array
    {
        $seen = ['budget' => $this->budget(), 'list' => $this->getJson('/api/budget/documents')->assertOk()->json()];
        foreach ([1, 2, 3] as $number) {
            $seen['document' . $number] = $this->getJson('/api/budget/documents/' . $number)->assertOk()->json();
        }
        $seen['draft'] = $this->getJson('/api/budget/draft')->assertOk()->json();
        $seen['digest'] = $this->digest('all');
        $seen['dashboard'] = $this->getJson('/api/budget/dashboard')->assertOk()->json();

        return $seen;
    }

    /** @return array{budget: array<string, mixed>, documents: list<array<string, mixed>>, draft: array<string, mixed>} строки базы как есть */
    private static function rows(string $budgetId): array
    {
        return [
            'budget' => (array) DB::table('budgets')->where('id', $budgetId)->sole(),
            'documents' => DB::table('documents')->where('budget_id', $budgetId)->orderBy('number')->get()
                ->map(static fn (object $row): array => (array) $row)->all(),
            'draft' => (array) DB::table('drafts')->where('budget_id', $budgetId)->first(),
        ];
    }

    /** Сервис ключей, который отказывает в одной операции. */
    private function failingKeys(string $operation): void
    {
        $real = $this->realKeys();
        $this->app->bind(KeyService::class, fn () => new class($real, $operation) implements KeyService {
            public function __construct(private readonly KeyService $real, private readonly string $fails)
            {
            }

            private function pass(string $operation): void
            {
                if ($operation === $this->fails) {
                    throw KeyServiceUnavailable::because('проверочный отказ');
                }
            }

            public function createKey(string $budgetId): void
            {
                $this->real->createKey($budgetId);
            }

            public function wrap(string $budgetId, #[\SensitiveParameter] string $dataKey): string
            {
                $this->pass('wrap');

                return $this->real->wrap($budgetId, $dataKey);
            }

            public function unwrap(string $budgetId, string $wrappedKey): string
            {
                return $this->real->unwrap($budgetId, $wrappedKey);
            }

            public function rotate(string $budgetId): void
            {
                $this->real->rotate($budgetId);
            }

            public function rewrap(string $budgetId, string $wrappedKey): string
            {
                $this->pass('rewrap');

                return $this->real->rewrap($budgetId, $wrappedKey);
            }

            public function has(string $budgetId): bool
            {
                return $this->real->has($budgetId);
            }

            public function destroy(string $budgetId): void
            {
                $this->real->destroy($budgetId);
            }
        });
    }

    public function testNewBudgetKeyVersionLeavesRecordsUntouchedAndReadable(): void
    {
        $budget = $this->budgetWithDraft();
        $seen = $this->everythingTheOwnerSees();
        $before = self::rows($budget->id);
        self::assertStringStartsWith('vault:v1:', $before['budget']['wrapped_key']);

        self::assertSame(0, Artisan::call('keys:rotate'));
        $output = Artisan::output();
        self::assertStringContainsString('Ключи бюджетов сменены, данные читаются: бюджетов 1, листов 3.', $output);
        foreach (self::MARKS as $mark) {
            self::assertStringNotContainsString($mark, $output);
        }

        // Изменилась только обёртка ключа данных: теперь она сделана второй версией ключа бюджета.
        $after = self::rows($budget->id);
        self::assertStringStartsWith('vault:v2:', $after['budget']['wrapped_key']);
        $expected = $before;
        $expected['budget']['wrapped_key'] = $after['budget']['wrapped_key'];
        self::assertSame($expected, $after);
        self::assertSame($seen, $this->everythingTheOwnerSees());

        // Обёртка из прежней копии базы по-прежнему разворачивается: старые копии остаются восстановимыми.
        $keys = $this->realKeys();
        self::assertSame(
            $keys->unwrap($budget->id, $before['budget']['wrapped_key']),
            $keys->unwrap($budget->id, $after['budget']['wrapped_key']),
        );
        // Работа продолжается как обычно.
        $this->commit($this->form('quick', [self::income('1 000')], [['envelopeId' => 'main', 'plus' => '1000', 'transfer' => '1000']], '2027-06-01'))->assertStatus(201);
    }

    public function testFailedKeyRotationChangesNothing(): void
    {
        $budget = $this->budgetWithDraft();
        $seen = $this->everythingTheOwnerSees();
        $before = self::rows($budget->id);

        $this->failingKeys('rewrap');
        self::assertSame(1, Artisan::call('keys:rotate'));
        self::assertStringContainsString('Сервис ключей ответил отказом', Artisan::output());
        self::assertSame($before, self::rows($budget->id));

        $this->breakKeyService();
        self::assertSame(1, Artisan::call('keys:rotate'));
        self::assertStringContainsString('Сервис ключей недоступен', Artisan::output());
        self::assertSame($before, self::rows($budget->id));

        $this->restoreKeyService();
        self::assertSame($seen, $this->everythingTheOwnerSees());
    }

    public function testNewDataKeyReencryptsEveryRecordAndKeepsTheContent(): void
    {
        $budget = $this->budgetWithDraft();
        $seen = $this->everythingTheOwnerSees();
        $before = self::rows($budget->id);
        $oldKey = $this->realKeys()->unwrap($budget->id, $budget->wrapped_key);

        // Смена ключа данных идёт только при остановленном приёме запросов.
        self::assertSame(1, Artisan::call('keys:reencrypt'));
        self::assertStringContainsString('Сначала остановите приём запросов', Artisan::output());
        self::assertSame($before, self::rows($budget->id));

        // Смена ключа идёт позже записи листов: время листов в базе при этом меняться не должно.
        $this->travel(10)->minutes();
        $this->app->maintenanceMode()->activate([]);
        try {
            $this->getJson('/api/budget')->assertStatus(503);
            self::assertSame(0, Artisan::call('keys:reencrypt'));
            $output = Artisan::output();
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }
        self::assertStringContainsString('Записи перешифрованы новыми ключами данных и читаются: бюджетов 1, листов 3.', $output);
        foreach (self::MARKS as $mark) {
            self::assertStringNotContainsString($mark, $output);
        }

        // Каждая зашифрованная запись стала другой, а всё открытое — номер, метка запроса, время — прежним.
        $after = self::rows($budget->id);
        self::assertSame(2, $after['budget']['key_version']);
        self::assertNotSame($before['budget']['wrapped_key'], $after['budget']['wrapped_key']);
        self::assertNotSame($before['budget']['state'], $after['budget']['state']);
        self::assertNotSame($before['draft']['record'], $after['draft']['record']);
        self::assertCount(3, $after['documents']);
        foreach ($after['documents'] as $index => $row) {
            self::assertNotSame($before['documents'][$index]['record'], $row['record']);
        }
        $open = static function (array $rows): array {
            unset($rows['budget']['wrapped_key'], $rows['budget']['state'], $rows['budget']['key_version'], $rows['draft']['record']);
            $rows['documents'] = array_map(static fn (array $row): array => array_diff_key($row, ['record' => true]), $rows['documents']);

            return $rows;
        };
        self::assertSame($open($before), $open($after));

        // Содержимое не изменилось ни в одной записи.
        self::assertSame($seen, $this->everythingTheOwnerSees());

        // Прежний ключ данных новые записи не открывает, новый — открывает.
        $cipher = new BudgetCipher();
        $newKey = $this->realKeys()->unwrap($budget->id, $after['budget']['wrapped_key']);
        self::assertNotSame($oldKey, $newKey);
        $binding = BudgetVault::binding($budget->id, 'state', $after['budget']['state_version'], 2);
        self::assertNotSame('', $cipher->decrypt($newKey, $after['budget']['state'], $binding));
        try {
            $cipher->decrypt($oldKey, $after['budget']['state'], $binding);
            self::fail('Прежний ключ данных открыл новую запись');
        } catch (IntegrityViolation) {
            self::addToAssertionCount(1);
        }
        // Прежняя запись, возвращённая на место из копии, с новым ключом не читается.
        DB::table('budgets')->where('id', $budget->id)->update(['state' => $before['budget']['state']]);
        $this->getJson('/api/budget')->assertStatus(500)->assertJsonPath('code', 'integrity');
        DB::table('budgets')->where('id', $budget->id)->update(['state' => $after['budget']['state']]);

        // Бюджет живёт дальше: новый лист, изменение последнего, PDF старого листа, вторая смена ключа.
        $this->commit($this->form('quick', [self::income('1 000')], [['envelopeId' => 'main', 'plus' => '1000', 'transfer' => '1000']], '2027-06-01'))->assertStatus(201);
        $this->putJson('/api/budget/documents/4', [
            'form' => $this->form('quick', [self::income('2 000')], [['envelopeId' => 'main', 'plus' => '2000', 'transfer' => '2000']], '2027-06-01'),
            'stateVersion' => $this->version(),
            'requestKey' => (string) Str::uuid(),
        ])->assertOk();
        self::assertStringStartsWith('%PDF-', (string) $this->get('/api/budget/documents/2/pdf')->assertOk()->getContent());
        self::assertSame(0, Artisan::call('keys:reencrypt', ['--online' => true]));
        self::assertStringContainsString('бюджетов 1, листов 4.', Artisan::output());
        self::assertSame(3, DB::table('budgets')->where('id', $budget->id)->value('key_version'));
        self::assertSame($seen['document2'], $this->getJson('/api/budget/documents/2')->assertOk()->json());
    }

    public function testReencryptionIsAllOrNothingAndTouchesOnlyTheChosenBudget(): void
    {
        $budget = $this->budgetWithDraft();
        $seen = $this->everythingTheOwnerSees();
        $before = self::rows($budget->id);
        // Сосед со своим бюджетом.
        $this->browser('neighbour')->verified('neighbour@example.test');
        $this->login('neighbour@example.test')->assertOk();
        $neighbour = Budget::query()->where('id', '!=', $budget->id)->sole();
        $neighbourBefore = self::rows($neighbour->id);
        $this->browser('default');

        // Отказ сервиса ключей на последнем шаге: листы уже перешифрованы внутри операции, но не записано ничего.
        $this->failingKeys('wrap');
        self::assertSame(1, Artisan::call('keys:reencrypt', ['--online' => true]));
        self::assertStringContainsString('Сервис ключей ответил отказом', Artisan::output());
        self::assertSame($before, self::rows($budget->id));
        self::assertSame($neighbourBefore, self::rows($neighbour->id));
        $this->restoreKeyService();
        self::assertSame($seen, $this->everythingTheOwnerSees());

        // Смена ключа одного бюджета не трогает соседний.
        self::assertSame(1, Artisan::call('keys:reencrypt', ['--online' => true, '--budget' => 'no-such-budget']));
        self::assertSame(0, Artisan::call('keys:reencrypt', ['--online' => true, '--budget' => $budget->id]));
        self::assertSame(2, DB::table('budgets')->where('id', $budget->id)->value('key_version'));
        self::assertSame($neighbourBefore, self::rows($neighbour->id));
        self::assertSame($seen, $this->everythingTheOwnerSees());
    }

    public function testReencryptionThatDoesNotGiveBackTheSameContentIsUndone(): void
    {
        $budget = $this->budgetWithDraft();
        $before = self::rows($budget->id);
        $seen = $this->everythingTheOwnerSees();

        // Шифр с ошибкой: запись читается, но содержимое уже не то же самое байт в байт.
        $this->app->bind(BudgetCipher::class, fn () => new class extends BudgetCipher {
            public function encrypt(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $plaintext, string $binding): string
            {
                return parent::encrypt($key, $plaintext . ' ', $binding);
            }
        });
        self::assertSame(1, Artisan::call('keys:reencrypt', ['--online' => true]));
        self::assertStringContainsString($budget->id, Artisan::output());
        $this->app->offsetUnset(BudgetCipher::class);

        // Ни одна запись не заменена, действует прежний ключ, разрешение на замену старых листов не осталось.
        self::assertSame($before, self::rows($budget->id));
        self::assertNotSame('on', DB::selectOne("SELECT current_setting('budget_plan.rekey', true) AS value")->value);
        self::assertSame($seen, $this->everythingTheOwnerSees());
    }

    public function testDatabaseRuleLetsOnlyReencryptionTouchOldSheets(): void
    {
        $budget = $this->budgetWithDraft();
        $first = DB::table('documents')->where('budget_id', $budget->id)->where('number', 1)->sole();
        $rejected = function (callable $change): void {
            // Отклонённое изменение не должно сорвать остальную проверку: оно идёт во вложенной операции.
            try {
                DB::transaction($change);
                self::fail('База приняла запрещённое изменение');
            } catch (QueryException $exception) {
                self::assertStringContainsString('documents:', $exception->getMessage());
            }
        };
        $change = static fn (array $values) => static fn () => DB::table('documents')->where('id', $first->id)->update($values);

        // Обычная работа: запись старого листа заменить нельзя.
        $rejected($change(['record' => 'подмена']));

        // Внутри операции смены ключа меняется только зашифрованная запись.
        DB::statement("SELECT set_config('budget_plan.rekey', 'on', true)");
        try {
            $rejected($change(['record' => 'подмена', 'number' => 9]));
            $rejected($change(['record' => 'подмена', 'request_key' => (string) Str::uuid()]));
            $rejected($change(['record' => 'подмена', 'updated_at' => now()->addDay()]));
            $rejected($change(['record' => 'подмена', 'created_at' => now()->addDay()]));
            $rejected(static fn () => DB::table('documents')->where('id', $first->id)->delete());
            self::assertSame(1, DB::transaction($change(['record' => $first->record])));
        } finally {
            DB::statement("SELECT set_config('budget_plan.rekey', 'off', true)");
        }

        // Команда смены ключа за собой это разрешение снимает.
        self::assertSame(0, Artisan::call('keys:reencrypt', ['--online' => true]));
        self::assertSame('off', DB::selectOne("SELECT current_setting('budget_plan.rekey', true) AS value")->value);
        $rejected($change(['record' => 'подмена']));
        $rejected(static fn () => DB::table('documents')->where('id', $first->id)->delete());
        $this->deleteJson('/api/budget/documents/1', ['stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('code', 'document_immutable');
    }

    public function testWriteWithAKeyThatWasReplacedIsRefused(): void
    {
        $budget = $this->budgetWithDraft();
        $owner = User::query()->where('email', 'owner@example.test')->sole();
        $vault = $this->app->make(BudgetVault::class);
        // Запрос успел открыть бюджет прежним ключом, а записать пытается уже после смены.
        $open = $vault->open($owner);
        self::assertSame(0, Artisan::call('keys:reencrypt', ['--online' => true]));
        $after = self::rows($budget->id);

        try {
            $vault->save($open, $open->state);
            self::fail('Запись прежним ключом прошла');
        } catch (StateConflict) {
            self::addToAssertionCount(1);
        }
        self::assertSame($after, self::rows($budget->id));
        $this->getJson('/api/budget')->assertOk();
    }

    public function testVerificationNamesBudgetsThatCannotBeRead(): void
    {
        $budget = $this->budgetWithDraft();
        $this->browser('neighbour')->verified('neighbour@example.test');
        $neighbour = Budget::query()->where('id', '!=', $budget->id)->sole();
        $this->browser('default');
        @file_put_contents($this->logFile(), '');

        self::assertSame(0, Artisan::call('budgets:verify'));
        self::assertStringContainsString('Прочитано без ошибок: бюджетов 2, листов 3.', Artisan::output());

        // Пропала строка последнего листа: учёт внутри зашифрованного состояния этого не прощает.
        $last = DB::table('documents')->where('budget_id', $budget->id)->where('number', 3)->sole();
        DB::table('documents')->where('id', $last->id)->delete();
        self::assertSame(1, Artisan::call('budgets:verify'));
        $output = Artisan::output();
        self::assertStringContainsString('Прочитано без ошибок: бюджетов 1, листов 0.', $output);
        self::assertStringContainsString('Записи не прошли проверку целостности: ' . $budget->id, $output);
        self::assertStringNotContainsString($neighbour->id, $output);
        DB::table('documents')->insert((array) $last);
        self::assertSame(0, Artisan::call('budgets:verify', ['--budget' => $budget->id]));

        // Черновик соседа, подложенный этому бюджету, тоже замечен.
        DB::table('drafts')->where('budget_id', $budget->id)->update(['record' => $neighbour->state]);
        self::assertSame(1, Artisan::call('budgets:verify'));
        self::assertStringContainsString('Записи не прошли проверку целостности: ' . $budget->id, Artisan::output());

        // Смена ключей такой бюджет не трогает и сообщает о нём.
        $before = self::rows($budget->id);
        self::assertSame(1, Artisan::call('keys:reencrypt', ['--online' => true]));
        self::assertSame($before, self::rows($budget->id));
        self::assertSame(2, DB::table('budgets')->where('id', $neighbour->id)->value('key_version'));

        foreach (self::MARKS as $mark) {
            self::assertStringNotContainsString($mark, (string) file_get_contents($this->logFile()));
        }
    }
}

<?php

namespace App\Vault;

use App\Keys\KeyService;
use App\Ledger\BudgetData;
use App\Models\Budget;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Единственный путь к данным бюджета. Бюджет всегда определяется по владельцу из сессии,
 * идентификаторы из запроса сюда не попадают.
 */
final class BudgetVault
{
    public function __construct(
        private readonly KeyService $keys,
        private readonly BudgetCipher $cipher,
    ) {
    }

    /** Создаёт бюджет владельца: ключ в сервисе ключей, обёрнутый ключ данных и пустое состояние. */
    public function create(User $user): Budget
    {
        $id = (string) Str::uuid();
        $this->keys->createKey($id);
        $dataKey = $this->cipher->newKey();
        try {
            $state = BudgetData::initial((string) config('app.budget_timezone'));

            return Budget::create([
                'id' => $id,
                'user_id' => $user->id,
                'wrapped_key' => $this->keys->wrap($id, $dataKey),
                'key_version' => 1,
                'state_version' => 1,
                'state' => $this->cipher->encrypt($dataKey, $this->encode($state), self::binding($id, 'state', 1, 1)),
            ]);
        } catch (Throwable $exception) {
            // Запись не создана: ключ без бюджета не оставляем. Ошибку уборки не показываем поверх исходной.
            rescue(fn () => $this->keys->destroy($id), report: false);
            throw $exception;
        } finally {
            sodium_memzero($dataKey);
        }
    }

    /**
     * Выполняет изменение бюджета одной операцией: строка бюджета заблокирована до конца,
     * при любой ошибке не записывается ничего.
     *
     * @template T
     * @param callable(OpenBudget): T $work
     * @return T
     */
    public function transaction(User $user, callable $work): mixed
    {
        return DB::transaction(fn () => $work($this->open($user, lock: true)));
    }

    public function open(User $user, bool $lock = false): OpenBudget
    {
        $query = Budget::query()->where('user_id', $user->id);
        $budget = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        $dataKey = $this->keys->unwrap($budget->id, $budget->wrapped_key);
        $json = $this->cipher->decrypt(
            $dataKey,
            $budget->state,
            self::binding($budget->id, 'state', $budget->state_version, $budget->key_version),
        );
        try {
            /** @var array<string, mixed> $state */
            $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new IntegrityViolation();
        }

        return new OpenBudget($budget->id, $budget->state_version, $budget->key_version, $state, $dataKey);
    }

    /**
     * Сохраняет новое состояние, если бюджет не изменился с момента чтения.
     *
     * @param array<string, mixed> $state
     */
    public function save(OpenBudget $open, array $state): OpenBudget
    {
        $next = $open->stateVersion + 1;
        $record = $this->cipher->encrypt(
            $open->dataKey(),
            $this->encode($state),
            self::binding($open->budgetId, 'state', $next, $open->keyVersion),
        );
        $updated = DB::table('budgets')
            ->where('id', $open->budgetId)
            ->where('state_version', $open->stateVersion)
            // Запись ключом, который успели сменить, не пройдёт.
            ->where('key_version', $open->keyVersion)
            ->update(['state' => $record, 'state_version' => $next, 'updated_at' => now()]);
        if ($updated !== 1) {
            throw new StateConflict();
        }

        return new OpenBudget($open->budgetId, $next, $open->keyVersion, $state, $open->dataKey());
    }

    /**
     * Шифрует отдельную запись бюджета (документ, черновик) ключом данных этого бюджета.
     *
     * @param array<string, mixed> $data
     */
    public function seal(OpenBudget $open, string $kind, int $sequence, array $data): string
    {
        return $this->cipher->encrypt(
            $open->dataKey(),
            $this->encode($data),
            self::binding($open->budgetId, $kind, $sequence, $open->keyVersion),
        );
    }

    /** @return array<string, mixed> */
    public function unseal(OpenBudget $open, string $kind, int $sequence, string $record): array
    {
        $json = $this->cipher->decrypt(
            $open->dataKey(),
            $record,
            self::binding($open->budgetId, $kind, $sequence, $open->keyVersion),
        );
        try {
            return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new IntegrityViolation();
        }
    }

    /** К чему привязана запись: бюджет, вид, номер и версия ключа данных. */
    public static function binding(string $budgetId, string $kind, int $number, int $keyVersion): string
    {
        return implode('|', ['budget-plan', $budgetId, $kind, $number, $keyVersion]);
    }

    /** @param array<string, mixed> $state */
    private function encode(array $state): string
    {
        return json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}

<?php

namespace App\Vault;

use App\Http\Controllers\DraftController;
use App\Keys\KeyService;
use App\Ledger\DocumentService;
use App\Models\Budget;
use Illuminate\Support\Facades\DB;

/**
 * Смена ключей бюджета и проверка, что бюджет читается. Содержимое записей не меняется (F31).
 *
 * Ключей два. Ключ бюджета живёт в сервисе ключей и наружу не выдаётся: его смена только
 * переоборачивает ключ данных, записи не трогаются. Ключ данных шифрует сами записи: его смена
 * перешифровывает состояние, все листы и черновик одной операцией.
 */
final class KeyRotation
{
    public function __construct(
        private readonly KeyService $keys,
        private readonly BudgetCipher $cipher,
    ) {
    }

    /** Новая версия ключа бюджета в сервисе ключей. Можно выполнять на работающем сервере. */
    public function rewrap(string $budgetId): void
    {
        DB::transaction(function () use ($budgetId): void {
            $budget = Budget::query()->lockForUpdate()->findOrFail($budgetId);
            $this->keys->rotate($budget->id);
            $wrapped = $this->keys->rewrap($budget->id, $budget->wrapped_key);

            // До записи проверяется, что новая обёртка даёт тот же ключ данных.
            $before = $this->keys->unwrap($budget->id, $budget->wrapped_key);
            $after = $this->keys->unwrap($budget->id, $wrapped);
            try {
                if (!hash_equals($before, $after)) {
                    throw new IntegrityViolation();
                }
            } finally {
                sodium_memzero($before);
                sodium_memzero($after);
            }
            DB::table('budgets')->where('id', $budget->id)->update(['wrapped_key' => $wrapped]);
        });
    }

    /**
     * Новый ключ данных: состояние, все листы и черновик перешифровываются.
     * Либо меняется всё, либо ничего.
     *
     * @return int число перешифрованных листов
     */
    public function reencrypt(string $budgetId): int
    {
        return DB::transaction(function () use ($budgetId): int {
            $budget = Budget::query()->lockForUpdate()->findOrFail($budgetId);
            $oldKey = $this->keys->unwrap($budget->id, $budget->wrapped_key);
            $newKey = $this->cipher->newKey();
            $oldVersion = $budget->key_version;
            $newVersion = $oldVersion + 1;
            try {
                $records = $this->records($budget, $oldKey, $oldVersion);

                // Правило базы пропускает замену записи неизменяемого листа только здесь.
                DB::statement("SELECT set_config('budget_plan.rekey', 'on', true)");
                try {
                    $documents = 0;
                    foreach ($records as $record) {
                        $binding = BudgetVault::binding($budget->id, $record['kind'], $record['number'], $newVersion);
                        $sealed = $this->cipher->encrypt($newKey, $record['plaintext'], $binding);
                        // Новая запись обязана дать в точности прежнее содержимое.
                        if (!hash_equals($record['plaintext'], $this->cipher->decrypt($newKey, $sealed, $binding))) {
                            throw new IntegrityViolation();
                        }
                        if ($record['kind'] === DocumentService::KIND) {
                            // Меняется только запись: номер, метка запроса и время остаются прежними.
                            DB::table('documents')->where('id', $record['id'])->update(['record' => $sealed]);
                            $documents++;
                        } elseif ($record['kind'] === DraftController::KIND) {
                            DB::table('drafts')->where('budget_id', $budget->id)->update(['record' => $sealed]);
                        } else {
                            $state = $sealed;
                        }
                    }
                } finally {
                    DB::statement("SELECT set_config('budget_plan.rekey', 'off', true)");
                }

                $updated = DB::table('budgets')
                    ->where('id', $budget->id)
                    ->where('key_version', $oldVersion)
                    ->where('state_version', $budget->state_version)
                    ->update([
                        'wrapped_key' => $this->keys->wrap($budget->id, $newKey),
                        'key_version' => $newVersion,
                        'state' => $state ?? throw new IntegrityViolation(),
                    ]);
                if ($updated !== 1) {
                    throw new StateConflict();
                }

                return $documents;
            } finally {
                sodium_memzero($oldKey);
                sodium_memzero($newKey);
            }
        });
    }

    /**
     * Читает бюджет целиком: состояние, каждый лист, черновик. Ничего не меняет.
     * Нужна после восстановления копии и после смены ключей.
     *
     * @return int число прочитанных листов
     */
    public function verify(string $budgetId): int
    {
        $budget = Budget::query()->findOrFail($budgetId);
        $key = $this->keys->unwrap($budget->id, $budget->wrapped_key);
        try {
            $documents = 0;
            foreach ($this->records($budget, $key, $budget->key_version) as $record) {
                if (json_decode($record['plaintext'], true) === null) {
                    throw new IntegrityViolation();
                }
                $documents += $record['kind'] === DocumentService::KIND ? 1 : 0;
            }

            return $documents;
        } finally {
            sodium_memzero($key);
        }
    }

    /**
     * Все записи бюджета открытым текстом: состояние, листы по порядку, черновик.
     *
     * @return list<array{kind: string, number: int, id: ?string, plaintext: string}>
     */
    private function records(Budget $budget, #[\SensitiveParameter] string $key, int $keyVersion): array
    {
        $open = fn (string $kind, int $number, string $record): string => $this->cipher->decrypt(
            $key,
            $record,
            BudgetVault::binding($budget->id, $kind, $number, $keyVersion),
        );

        $stateJson = $open('state', $budget->state_version, $budget->state);
        $state = json_decode($stateJson, true);
        // У бюджета без листов учёта листов ещё нет: это пустой список.
        $sequences = is_array($state) ? ($state['documentSequences'] ?? []) : null;
        if (!is_array($sequences)) {
            throw new IntegrityViolation();
        }
        $records = [['kind' => 'state', 'number' => $budget->state_version, 'id' => null, 'plaintext' => $stateJson]];

        $rows = DB::table('documents')->where('budget_id', $budget->id)->orderBy('number')->get();
        // Число листов обязано совпасть с учётом внутри зашифрованного состояния.
        if ($rows->count() !== count($sequences)) {
            throw new IntegrityViolation();
        }
        foreach ($rows as $row) {
            $sequence = $sequences[(int) $row->number - 1] ?? null;
            if (!is_int($sequence)) {
                throw new IntegrityViolation();
            }
            $records[] = [
                'kind' => DocumentService::KIND,
                'number' => $sequence,
                'id' => (string) $row->id,
                'plaintext' => $open(DocumentService::KIND, $sequence, $row->record),
            ];
        }

        $draft = DB::table('drafts')->where('budget_id', $budget->id)->first();
        if ($draft !== null) {
            $records[] = [
                'kind' => DraftController::KIND,
                'number' => (int) $draft->version,
                'id' => null,
                'plaintext' => $open(DraftController::KIND, (int) $draft->version, $draft->record),
            ];
        }

        return $records;
    }
}

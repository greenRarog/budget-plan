<?php

namespace App\Account;

use App\Keys\KeyService;
use App\Models\Budget;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Удаление аккаунта вместе со всей историей (R02). Немедленное и необратимое.
 *
 * Порядок выбран так, чтобы ни при каком сбое не осталось читаемых данных без возможности
 * довести удаление до конца:
 *   1. проверяется, что журнал удалений доступен для записи;
 *   2. уничтожается ключ бюджета в сервисе ключей — с этого момента данные не расшифровать
 *      ни из базы, ни из её копий; если сервис ключей недоступен, не удаляется ничего;
 *   3. идентификаторы вносятся в журнал удалений;
 *   4. одной операцией стираются листы, черновик, бюджет, сессии, ссылки сброса пароля и аккаунт.
 * Сбой после шага 2 оставляет аккаунт с нечитаемым бюджетом: удаление повторяется владельцем
 * или командой deletions:apply и проходит до конца.
 */
final class AccountEraser
{
    public function __construct(
        private readonly KeyService $keys,
        private readonly DeletionLedger $ledger,
    ) {
    }

    public function erase(User $user): void
    {
        $this->ledger->prepare();

        DB::transaction(function () use ($user): void {
            // Строки аккаунта и бюджета заблокированы: фиксация листа из другой вкладки дождётся конца.
            $locked = User::query()->lockForUpdate()->find($user->id);
            if ($locked === null) {
                return;
            }
            $budget = Budget::query()->where('user_id', $locked->id)->lockForUpdate()->first();
            if ($budget !== null) {
                $this->keys->destroy($budget->id);
            }
            $this->ledger->append($locked->id, $budget?->id);
            self::removeRows($locked->id, $budget?->id);
        });
    }

    /**
     * Повторяет удаление по записи журнала: после восстановления копии базы или сервиса ключей.
     *
     * @return array{rows: bool, key: bool} что пришлось убрать
     */
    public function repeat(string $userId, ?string $budgetId): array
    {
        return DB::transaction(function () use ($userId, $budgetId): array {
            User::query()->lockForUpdate()->find($userId);
            // Бюджет ищется и по своему идентификатору, и по владельцу: журнал мог не успеть его узнать.
            $budgetIds = Budget::query()
                ->where('user_id', $userId)
                ->when($budgetId !== null, fn ($query) => $query->orWhere('id', $budgetId))
                ->lockForUpdate()
                ->pluck('id')
                ->all();
            $keyIds = array_values(array_unique([...$budgetIds, ...($budgetId === null ? [] : [$budgetId])]));

            $key = false;
            foreach ($keyIds as $id) {
                if ($this->keys->has($id)) {
                    $this->keys->destroy($id);
                    $key = true;
                }
            }
            $rows = false;
            foreach ($budgetIds as $id) {
                $rows = true;
                self::removeBudget($id);
            }
            $rows = self::removeUser($userId) || $rows;

            return ['rows' => $rows, 'key' => $key];
        });
    }

    private static function removeRows(string $userId, ?string $budgetId): void
    {
        if ($budgetId !== null) {
            self::removeBudget($budgetId);
        }
        self::removeUser($userId);
    }

    private static function removeBudget(string $budgetId): void
    {
        // Правило базы разрешает удалять только последний лист, поэтому листы стираются с конца.
        $numbers = DB::table('documents')->where('budget_id', $budgetId)->orderByDesc('number')->pluck('number');
        foreach ($numbers as $number) {
            DB::table('documents')->where('budget_id', $budgetId)->where('number', $number)->delete();
        }
        DB::table('drafts')->where('budget_id', $budgetId)->delete();
        DB::table('budgets')->where('id', $budgetId)->delete();
    }

    private static function removeUser(string $userId): bool
    {
        $email = DB::table('users')->where('id', $userId)->value('email');
        DB::table('sessions')->where('user_id', $userId)->delete();
        if ($email !== null) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        }

        return DB::table('users')->where('id', $userId)->delete() > 0;
    }
}

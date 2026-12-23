<?php

namespace App\Console\Commands;

use App\Keys\KeyService;
use App\Vault\KeyRotation;

/** Проверка после восстановления копии и после смены ключей: каждый бюджет читается целиком. */
final class VerifyBudgets extends BudgetSweep
{
    protected $signature = 'budgets:verify {--budget= : только этот бюджет}';

    protected $description = 'Проверить, что состояние, листы и черновик каждого бюджета расшифровываются';

    public function handle(KeyService $keys, KeyRotation $rotation): int
    {
        return $this->sweep($keys, fn (string $id): int => $rotation->verify($id), 'Прочитано без ошибок');
    }
}

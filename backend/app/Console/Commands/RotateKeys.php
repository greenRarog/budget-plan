<?php

namespace App\Console\Commands;

use App\Keys\KeyService;
use App\Vault\KeyRotation;

/** Смена ключей бюджетов в сервисе ключей. Записи не трогаются, сервер можно не останавливать. */
final class RotateKeys extends BudgetSweep
{
    protected $signature = 'keys:rotate {--budget= : только этот бюджет}';

    protected $description = 'Выпустить новую версию ключа каждого бюджета и переобернуть ключ данных';

    public function handle(KeyService $keys, KeyRotation $rotation): int
    {
        return $this->sweep($keys, function (string $id) use ($rotation): int {
            $rotation->rewrap($id);

            return $rotation->verify($id);
        }, 'Ключи бюджетов сменены, данные читаются');
    }
}

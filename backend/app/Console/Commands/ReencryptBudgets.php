<?php

namespace App\Console\Commands;

use App\Keys\KeyService;
use App\Vault\KeyRotation;

/**
 * Смена ключа данных: все записи бюджета перешифровываются, содержимое не меняется.
 *
 * Запрос, который читает бюджет в момент смены, может получить ошибку, поэтому команда
 * работает при остановленном приёме запросов (php artisan down).
 */
final class ReencryptBudgets extends BudgetSweep
{
    protected $signature = 'keys:reencrypt {--budget= : только этот бюджет} {--online : не требовать остановки приёма запросов}';

    protected $description = 'Выдать каждому бюджету новый ключ данных и перешифровать его записи';

    public function handle(KeyService $keys, KeyRotation $rotation): int
    {
        if (!$this->option('online') && !$this->laravel->isDownForMaintenance()) {
            $this->error('Сначала остановите приём запросов: php artisan down. После смены ключей: php artisan up.');

            return self::FAILURE;
        }

        return $this->sweep($keys, function (string $id) use ($rotation): int {
            $rotation->reencrypt($id);

            return $rotation->verify($id);
        }, 'Записи перешифрованы новыми ключами данных и читаются');
    }
}

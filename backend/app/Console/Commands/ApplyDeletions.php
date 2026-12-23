<?php

namespace App\Console\Commands;

use App\Account\AccountEraser;
use App\Account\DeletionLedger;
use App\Keys\KeyServiceUnavailable;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Повторяет удаления из журнала. Обязательна после любого восстановления копии базы
 * или сервиса ключей, до открытия сервера для людей. Повторный запуск безвреден.
 */
final class ApplyDeletions extends Command
{
    protected $signature = 'deletions:apply';

    protected $description = 'Повторить удаления аккаунтов из журнала удалений';

    public function handle(DeletionLedger $ledger, AccountEraser $eraser): int
    {
        try {
            $entries = $ledger->entries();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $rows = 0;
        $keys = 0;
        foreach ($entries as $entry) {
            try {
                $result = $eraser->repeat($entry['userId'], $entry['budgetId']);
            } catch (KeyServiceUnavailable) {
                $this->error('Сервис ключей недоступен. Удаления применены не все: повторите команду.');

                return self::FAILURE;
            }
            $rows += $result['rows'] ? 1 : 0;
            $keys += $result['key'] ? 1 : 0;
        }
        $this->info(sprintf(
            'Записей в журнале: %d. Возвращённых аккаунтов удалено: %d. Возвращённых ключей уничтожено: %d.',
            count($entries),
            $rows,
            $keys,
        ));

        return self::SUCCESS;
    }
}

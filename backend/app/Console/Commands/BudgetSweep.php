<?php

namespace App\Console\Commands;

use App\Keys\KeyService;
use App\Keys\KeyServiceUnavailable;
use App\Models\Budget;
use App\Vault\IntegrityViolation;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Общая часть служебных команд, которые обходят бюджеты. В вывод попадают только счётчики
 * и случайные идентификаторы бюджетов: ни адресов почты, ни содержимого.
 */
abstract class BudgetSweep extends Command
{
    /**
     * Выполняет работу для каждого бюджета и сообщает итог.
     *
     * @param callable(string): int $work возвращает число обработанных листов
     */
    protected function sweep(KeyService $keys, callable $work, string $done): int
    {
        $only = $this->option('budget');
        // Идентификатор бюджета — случайный UUID. Что-то другое базе не передаётся.
        $known = $only === null || Str::isUuid($only);
        $ids = $known
            ? Budget::query()->when($only !== null, fn ($query) => $query->where('id', $only))->orderBy('id')->pluck('id')
            : collect();
        if ($only !== null && $ids->isEmpty()) {
            $this->error('Бюджет не найден.');

            return self::FAILURE;
        }

        $budgets = 0;
        $documents = 0;
        $withoutKey = [];
        $broken = [];
        foreach ($ids as $id) {
            try {
                $documents += $work($id);
                $budgets++;
            } catch (IntegrityViolation) {
                $broken[] = $id;
            } catch (KeyServiceUnavailable $exception) {
                try {
                    $missing = !$keys->has($id);
                } catch (KeyServiceUnavailable) {
                    $this->error('Сервис ключей недоступен. Работа остановлена, начатое изменение отменено.');

                    return self::FAILURE;
                }
                if (!$missing) {
                    $this->error('Сервис ключей ответил отказом. Работа остановлена, начатое изменение отменено.');

                    return self::FAILURE;
                }
                $withoutKey[] = $id;
            }
        }

        $this->info(sprintf('%s: бюджетов %d, листов %d.', $done, $budgets, $documents));
        foreach ($withoutKey as $id) {
            $this->warn('Ключ уничтожен, бюджет не читается: ' . $id);
        }
        foreach ($broken as $id) {
            $this->error('Записи не прошли проверку целостности: ' . $id);
        }
        if ($withoutKey !== []) {
            $this->warn('Бюджеты без ключа остаются от удалённых аккаунтов после восстановления копии. Их убирает команда deletions:apply.');
        }

        return $withoutKey === [] && $broken === [] ? self::SUCCESS : self::FAILURE;
    }
}

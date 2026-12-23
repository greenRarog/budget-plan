<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/** Как набрать сумму наименьшим числом купюр из разрешённых номиналов. */
final class ChangeTable
{
    private const int UNREACHABLE = PHP_INT_MAX;

    /** @var list<int> минимальное число купюр на сумму в шагах по 500 ₽ */
    private array $pieces = [0];

    /** @var list<?Denomination> последняя купюра оптимального набора */
    private array $last = [null];

    /** @param list<Denomination> $allowed */
    public function __construct(private readonly array $allowed)
    {
    }

    /** Набор на точную сумму или null, если разрешёнными номиналами её не набрать. */
    public function exact(int $units): ?Notes
    {
        $this->extend($units);
        if ($this->pieces[$units] === self::UNREACHABLE) {
            return null;
        }

        $notes = Notes::none();
        while ($units > 0) {
            $denomination = $this->last[$units];
            assert($denomination !== null);
            $notes = $notes->add($denomination, 1);
            $units -= $denomination->units();
        }

        return $notes;
    }

    /** Наибольшая набираемая сумма не больше заданной, в шагах по 500 ₽. */
    public function reachableUpTo(int $units): int
    {
        $this->extend($units);
        while ($this->pieces[$units] === self::UNREACHABLE) {
            $units--;
        }

        return $units;
    }

    private function extend(int $units): void
    {
        for ($value = count($this->pieces); $value <= $units; $value++) {
            $best = self::UNREACHABLE;
            $last = null;
            foreach (Denomination::descending() as $denomination) {
                $rest = $value - $denomination->units();
                if (!in_array($denomination, $this->allowed, true) || $rest < 0) {
                    continue;
                }
                if ($this->pieces[$rest] !== self::UNREACHABLE && $this->pieces[$rest] + 1 < $best) {
                    $best = $this->pieces[$rest] + 1;
                    $last = $denomination;
                }
            }
            $this->pieces[] = $best;
            $this->last[] = $last;
        }
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/**
 * Как набрать сумму наименьшим числом купюр из разрешённых номиналов.
 *
 * Таблица строится только для сумм до TAIL_UNITS. Всё сверх этого набирается самой крупной
 * разрешённой купюрой: в наборе с наименьшим числом купюр более мелкий номинал d встречается
 * меньше НОК(d, L) / d раз, иначе эти купюры заменяются меньшим числом крупных L. Для рублёвых
 * номиналов мелких купюр в таком наборе не больше чем на 26 200 ₽, поэтому хвост в 40 000 ₽
 * с запасом покрывает и точный набор, и поиск ближайшей набираемой суммы.
 */
final class ChangeTable
{
    private const int UNREACHABLE = PHP_INT_MAX;
    private const int TAIL_UNITS = 400;

    /** @var list<int> минимальное число купюр на сумму в шагах по 100 ₽ */
    private array $pieces = [0];

    /** @var list<?Denomination> последняя купюра оптимального набора */
    private array $last = [null];

    private readonly ?Denomination $largest;

    /** @param list<Denomination> $allowed */
    public function __construct(private readonly array $allowed)
    {
        $largest = null;
        foreach ($allowed as $denomination) {
            if ($largest === null || $denomination->units() > $largest->units()) {
                $largest = $denomination;
            }
        }
        $this->largest = $largest;
    }

    /** Набор на точную сумму или null, если разрешёнными номиналами её не набрать. */
    public function exact(int $units): ?Notes
    {
        if ($this->largest === null) {
            // Без разрешённых номиналов набирается только ноль.
            return $units === 0 ? Notes::none() : null;
        }
        $bulk = $this->bulk($units);
        $units -= $bulk * $this->largest->units();
        $this->extend($units);
        if ($this->pieces[$units] === self::UNREACHABLE) {
            return null;
        }

        $notes = Notes::none()->add($this->largest, $bulk);
        while ($units > 0) {
            $denomination = $this->last[$units];
            assert($denomination !== null);
            $notes = $notes->add($denomination, 1);
            $units -= $denomination->units();
        }

        return $notes;
    }

    /** Наибольшая набираемая сумма не больше заданной, в шагах по 100 ₽. */
    public function reachableUpTo(int $units): int
    {
        if ($this->largest === null) {
            return 0;
        }
        $bulk = $this->bulk($units);
        $units -= $bulk * $this->largest->units();
        $this->extend($units);
        while ($this->pieces[$units] === self::UNREACHABLE) {
            $units--;
        }

        return $units + $bulk * $this->largest->units();
    }

    /** Сколько самых крупных купюр берётся сразу, чтобы таблица осталась короткой. */
    private function bulk(int $units): int
    {
        assert($this->largest !== null);

        return max(0, intdiv($units - self::TAIL_UNITS, $this->largest->units()));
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

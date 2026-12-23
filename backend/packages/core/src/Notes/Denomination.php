<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/** Купюры рубля от 500 ₽: меньшие в раскладке не участвуют (R08). */
enum Denomination: int
{
    case R5000 = 5000;
    case R2000 = 2000;
    case R1000 = 1000;
    case R500 = 500;

    public const int UNIT_KOPECKS = 50_000;

    /** Номинал в шагах по 500 ₽. */
    public function units(): int
    {
        return intdiv($this->value, 500);
    }

    /** @return list<self> от крупных к мелким */
    public static function descending(): array
    {
        return [self::R5000, self::R2000, self::R1000, self::R500];
    }
}

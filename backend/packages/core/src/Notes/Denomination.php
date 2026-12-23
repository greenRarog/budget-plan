<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/** Купюры рубля от 100 ₽: меньшие в раскладке не участвуют (R08). */
enum Denomination: int
{
    case R5000 = 5000;
    case R2000 = 2000;
    case R1000 = 1000;
    case R500 = 500;
    case R200 = 200;
    case R100 = 100;

    /** Шаг подбора купюр: самая мелкая купюра. Совпадает с шагом округления остатков. */
    public const int UNIT_KOPECKS = 10_000;

    /** Номинал в шагах по 100 ₽. */
    public function units(): int
    {
        return intdiv($this->value, 100);
    }

    /** @return list<self> от крупных к мелким */
    public static function descending(): array
    {
        return [self::R5000, self::R2000, self::R1000, self::R500, self::R200, self::R100];
    }
}

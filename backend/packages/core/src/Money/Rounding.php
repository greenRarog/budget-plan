<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Money;

/** Округление сверенного остатка до ближайших 100 ₽, половина — от нуля (R06, F03). */
final class Rounding
{
    public const int STEP_KOPECKS = 10_000;

    public static function toNearestStep(Money $exact, int $stepKopecks = self::STEP_KOPECKS): Money
    {
        $absolute = abs($exact->kopecks);
        $steps = intdiv($absolute, $stepKopecks);
        if (($absolute % $stepKopecks) * 2 >= $stepKopecks) {
            $steps++;
        }
        $rounded = $steps * $stepKopecks;

        return Money::ofKopecks($exact->isNegative() ? -$rounded : $rounded);
    }
}

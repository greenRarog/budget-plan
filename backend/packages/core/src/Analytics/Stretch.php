<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;

/**
 * Отрезок между двумя сверками. Расход известен только за отрезок целиком,
 * поэтому по дням и месяцам он не делится (решение владельца от 22.12.2026).
 */
final readonly class Stretch
{
    /**
     * @param int $skippedPlaces сколько мест не сверено в конце отрезка; их расход попадёт в следующий отрезок
     */
    public function __construct(
        public Day $from,
        public Day $to,
        public Money $consumption,
        public Money $unaccountedInflow,
        public Money $consumptionExact,
        public Money $unaccountedInflowExact,
        public int $skippedPlaces,
    ) {
    }

    public function isComplete(): bool
    {
        return $this->skippedPlaces === 0;
    }
}

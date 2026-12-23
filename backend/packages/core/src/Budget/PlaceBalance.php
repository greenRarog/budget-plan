<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Budget;

use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;

/**
 * Остаток одного места хранения.
 *
 * plan — округлённый при сверке остаток с последующими движениями, по нему строится лист.
 * exact — точное введённое значение с теми же движениями, по нему проверяется исполнимость.
 */
final readonly class PlaceBalance
{
    public function __construct(
        public Money $plan,
        public Money $exact,
        public ?Day $reconciledOn = null,
    ) {
    }

    public static function empty(): self
    {
        return new self(Money::zero(), Money::zero());
    }

    public function isEmpty(): bool
    {
        return $this->plan->isZero() && $this->exact->isZero();
    }
}

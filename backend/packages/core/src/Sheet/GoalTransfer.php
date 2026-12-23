<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Money\Money;

/** Перевод между основным счётом и банковской целью конверта. Выше нуля — на цель, ниже — с цели. */
final readonly class GoalTransfer
{
    public function __construct(
        public string $envelopeId,
        public Money $plan,
        public Money $actual,
    ) {
    }
}

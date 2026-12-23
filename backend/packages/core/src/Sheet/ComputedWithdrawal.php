<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;

final readonly class ComputedWithdrawal
{
    public function __construct(
        public Place $place,
        public WithdrawalKind $kind,
        public string $purpose,
        public Money $plan,
        public Money $actual,
    ) {
    }
}

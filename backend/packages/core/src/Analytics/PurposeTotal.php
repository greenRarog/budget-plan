<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\WithdrawalKind;

/** Изъятия за период с одним назначением: по плану и фактически выведенная сумма. */
final readonly class PurposeTotal
{
    public function __construct(
        public WithdrawalKind $kind,
        public string $purpose,
        public Money $plan,
        public Money $actual,
    ) {
    }
}

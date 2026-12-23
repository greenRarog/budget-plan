<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;

/** Изъятие выводит деньги конверта за пределы бюджета (R07). */
final readonly class Withdrawal
{
    public function __construct(
        public Place $place,
        public Money $amount,
        public WithdrawalKind $kind,
        public string $purpose,
    ) {
    }
}

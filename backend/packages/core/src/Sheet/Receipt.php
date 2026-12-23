<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;

final readonly class Receipt
{
    /**
     * @param bool $alreadyCredited для банковского поступления: деньги уже видны в балансе основного счёта
     */
    public function __construct(
        public string $source,
        public Money $amount,
        public Place $place,
        public ReceiptKind $kind = ReceiptKind::Income,
        public bool $alreadyCredited = true,
    ) {
    }
}

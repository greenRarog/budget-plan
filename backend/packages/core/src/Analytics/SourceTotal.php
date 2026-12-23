<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\ReceiptKind;

/** Сколько пришло за период из одного источника. Доход и возврат из хранения не смешиваются. */
final readonly class SourceTotal
{
    public function __construct(
        public ReceiptKind $kind,
        public string $source,
        public Money $amount,
    ) {
    }
}

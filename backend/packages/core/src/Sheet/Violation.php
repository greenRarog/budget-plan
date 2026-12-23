<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;

final readonly class Violation
{
    public function __construct(
        public ViolationCode $code,
        public ?string $envelopeId = null,
        public ?Place $place = null,
        public ?Money $amount = null,
        public ?string $detail = null,
    ) {
    }
}

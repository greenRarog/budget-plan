<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tree;

use BudgetPlan\Core\Budget\PlaceBalance;
use BudgetPlan\Core\Money\Money;

/** Итог узла: у конверта — его остатки, у группы — сумма всех конвертов внутри неё. */
final readonly class NodeTotals
{
    public function __construct(
        public Money $cashPlan,
        public Money $cashExact,
        public Money $bankPlan,
        public Money $bankExact,
    ) {
    }

    public static function zero(): self
    {
        return new self(Money::zero(), Money::zero(), Money::zero(), Money::zero());
    }

    public static function of(PlaceBalance $cash, PlaceBalance $bank): self
    {
        return new self($cash->plan, $cash->exact, $bank->plan, $bank->exact);
    }

    public function plus(self $other): self
    {
        return new self(
            $this->cashPlan->plus($other->cashPlan),
            $this->cashExact->plus($other->cashExact),
            $this->bankPlan->plus($other->bankPlan),
            $this->bankExact->plus($other->bankExact),
        );
    }

    public function plan(): Money
    {
        return $this->cashPlan->plus($this->bankPlan);
    }

    public function exact(): Money
    {
        return $this->cashExact->plus($this->bankExact);
    }
}

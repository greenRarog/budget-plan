<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Budget;

final readonly class EnvelopeState
{
    public function __construct(
        public string $id,
        public EnvelopeType $type,
        public PlaceBalance $cash,
        public PlaceBalance $bank,
    ) {
    }

    public static function new(string $id, EnvelopeType $type): self
    {
        return new self($id, $type, PlaceBalance::empty(), PlaceBalance::empty());
    }

    public function balance(Place $place): PlaceBalance
    {
        return $place === Place::Cash ? $this->cash : $this->bank;
    }

    /** Архивировать можно только конверт без денег в обоих местах, включая точные остатки. */
    public function canBeArchived(): bool
    {
        return $this->cash->isEmpty() && $this->bank->isEmpty();
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;

/** Строка рассчитанного документа: остаток, плюс, сумма, перенос, итог — как на бумажном листе. */
final readonly class ComputedRow
{
    /**
     * @param Money $transferActual перенос с учётом точного остатка опустошённой банковской цели
     * @param list<ComputedWithdrawal> $withdrawals
     */
    public function __construct(
        public string $envelopeId,
        public EnvelopeType $type,
        public bool $isMain,
        public ComputedPlace $cash,
        public ComputedPlace $bank,
        public Money $plus,
        public Money $transfer,
        public Money $transferActual,
        public array $withdrawals,
        public string $note,
    ) {
    }

    /** «Сумма» листа: остаток наличными плюс «плюс». */
    public function sum(): Money
    {
        return $this->cash->startPlan->plus($this->plus);
    }

    public function place(Place $place): ComputedPlace
    {
        return $place === Place::Cash ? $this->cash : $this->bank;
    }
}

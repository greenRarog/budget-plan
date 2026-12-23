<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\PlaceBalance;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;

/** Одно место хранения в строке рассчитанного документа. */
final readonly class ComputedPlace
{
    /**
     * @param PlaceBalance $accounted остаток по учёту до документа
     * @param Money $startPlan остаток после сверки, округлённый; с него начинается раскладка
     * @param Money $startExact то же по точному значению
     * @param Money $change плановое изменение места в документе
     * @param bool $emptied место опустошено целиком: фактически выведен весь точный остаток
     * @param Money $drift плановая сумма вывода минус фактическая при опустошении
     */
    public function __construct(
        public PlaceBalance $accounted,
        public ReconciliationStatus $status,
        public Money $startPlan,
        public Money $startExact,
        public Money $change,
        public Money $withdrawnPlan,
        public Money $withdrawnActual,
        public Money $endPlan,
        public Money $endExact,
        public bool $emptied,
        public Money $drift,
        public ?Day $reconciledOn,
    ) {
    }

    public function isReconciled(): bool
    {
        return $this->status !== ReconciliationStatus::Skipped;
    }

    /** Разница сверки по плану: сверенный остаток минус учтённый. Ниже нуля — потрачено. */
    public function differencePlan(): Money
    {
        return $this->startPlan->minus($this->accounted->plan);
    }

    public function differenceExact(): Money
    {
        return $this->startExact->minus($this->accounted->exact);
    }

    public function endBalance(): PlaceBalance
    {
        return new PlaceBalance($this->endPlan, $this->endExact, $this->reconciledOn);
    }
}

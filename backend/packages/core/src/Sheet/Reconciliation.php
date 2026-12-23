<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Money\Money;

/** Сверка одного места хранения в строке листа (F04). */
final readonly class Reconciliation
{
    private function __construct(
        public ReconciliationStatus $status,
        public ?Money $entered,
    ) {
    }

    public static function confirmed(): self
    {
        return new self(ReconciliationStatus::Confirmed, null);
    }

    /**
     * Для основного счёта вводится видимый баланс из банка; уже зачисленные
     * поступления документа вычитаются при расчёте.
     */
    public static function entered(Money $exact): self
    {
        return new self(ReconciliationStatus::Entered, $exact);
    }

    public static function skipped(): self
    {
        return new self(ReconciliationStatus::Skipped, null);
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Money\Money;

/**
 * Строка листа, как её вводит пользователь.
 *
 * plus — сколько добавить конверту; отрицательное значение высвобождает деньги.
 * transfer — «перенос»: сколько из суммы уходит в банк; отрицательное значение
 * возвращает деньги из банка в наличные.
 */
final readonly class RowInput
{
    /** @param list<Withdrawal> $withdrawals */
    public function __construct(
        public string $envelopeId,
        public Reconciliation $cash,
        public Reconciliation $bank,
        public Money $plus,
        public Money $transfer,
        public array $withdrawals = [],
        public string $note = '',
    ) {
    }

    /** Строка, которой пользователь не касался: без сверки и без движений. */
    public static function untouched(string $envelopeId): self
    {
        return new self(
            $envelopeId,
            Reconciliation::skipped(),
            Reconciliation::skipped(),
            Money::zero(),
            Money::zero(),
        );
    }
}

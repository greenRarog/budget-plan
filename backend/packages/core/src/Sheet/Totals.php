<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Money\Money;

final readonly class Totals
{
    /**
     * @param Money $reconciliationSaldoPlan учтённые остатки минус сверенные по всем сверенным местам;
     *                                       выше нуля — оценка потребления, ниже — неучтённый приход
     * @param Money $initialBalance начальные остатки начальной ревизии; не доход и не приход
     */
    public function __construct(
        public Money $receipts,
        public Money $income,
        public Money $storageReturns,
        public Money $cashReceipts,
        public Money $bankReceipts,
        public Money $distributed,
        public Money $withdrawnStoragePlan,
        public Money $withdrawnStorageActual,
        public Money $withdrawnTargetPlan,
        public Money $withdrawnTargetActual,
        public Money $reconciliationSaldoPlan,
        public Money $reconciliationSaldoExact,
        public Money $initialBalance,
        public int $reconciledPlaces,
        public int $skippedPlaces,
    ) {
    }

    /** «Осталось распределить». Ниже нуля — распределено больше, чем пришло. */
    public function remaining(): Money
    {
        return $this->receipts->minus($this->distributed);
    }

    public function consumption(): Money
    {
        return $this->reconciliationSaldoPlan->positivePart();
    }

    public function unaccountedInflow(): Money
    {
        return $this->reconciliationSaldoPlan->negativePart();
    }

    public function consumptionExact(): Money
    {
        return $this->reconciliationSaldoExact->positivePart();
    }

    public function unaccountedInflowExact(): Money
    {
        return $this->reconciliationSaldoExact->negativePart();
    }
}

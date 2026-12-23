<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Money\Money;

/** Числа дайджеста за период (R10). */
final readonly class PeriodDigest
{
    /**
     * @param Money $allocated выделено конвертам: всё распределённое за период
     * @param array<string, Money> $allocatedByEnvelope сумма «плюсов» конверта, со знаком
     * @param list<Stretch> $stretches отрезки между сверками, завершившиеся в периоде
     * @param Money $savedGrowth прирост остатков накоплений и резерва
     * @param Money $saved отложено = прирост + изъятия на хранение − возвраты из хранения
     * @param Money $consumptionExact оценка потребления по точным остаткам
     * @param list<SourceTotal> $sources поступления по источникам, в порядке первого появления
     * @param list<PurposeTotal> $purposes изъятия по назначениям, в порядке первого появления
     * @param list<int> $documentNumbers номера документов, попавших в период по своей дате
     * @param Money $initialBalance остатки, введённые начальной ревизией, если она попала в период
     */
    public function __construct(
        public Money $income,
        public Money $storageReturns,
        public Money $allocated,
        public array $allocatedByEnvelope,
        public Money $withdrawnToStorage,
        public Money $withdrawnToTarget,
        public array $stretches,
        public Money $consumption,
        public Money $unaccountedInflow,
        public Money $savedGrowth,
        public Money $saved,
        public Money $consumptionExact,
        public Money $unaccountedInflowExact,
        public array $sources,
        public array $purposes,
        public array $documentNumbers,
        public Money $initialBalance,
    ) {
    }

    /** До первой пары сверок оценить потребление нельзя. */
    public function hasConsumptionData(): bool
    {
        return $this->stretches !== [];
    }

    /**
     * На сколько изменился плановый итог бюджета за период: введённые начальные остатки
     * плюс поступления минус изъятия минус потрачено плюс неучтённый приход.
     */
    public function balanceChange(): Money
    {
        return $this->initialBalance
            ->plus($this->allocated)
            ->minus($this->withdrawnToStorage)
            ->minus($this->withdrawnToTarget)
            ->minus($this->consumption)
            ->plus($this->unaccountedInflow);
    }
}

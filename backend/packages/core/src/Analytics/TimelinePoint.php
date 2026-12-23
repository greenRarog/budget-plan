<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Tree\NodeTotals;

/** Остатки бюджета по типам конвертов сразу после одного документа. */
final readonly class TimelinePoint
{
    /** @param array<string, NodeTotals> $byType тип конверта => остатки; перечислены все типы */
    public function __construct(
        public int $number,
        public Day $date,
        public DocumentType $type,
        public array $byType,
    ) {
    }

    public function total(): NodeTotals
    {
        return array_reduce($this->byType, static fn (NodeTotals $sum, NodeTotals $part) => $sum->plus($part), NodeTotals::zero());
    }

    /** Накопления и резерв вместе — то, что входит в «отложено». */
    public function saved(): NodeTotals
    {
        $sum = NodeTotals::zero();
        foreach (EnvelopeType::cases() as $type) {
            if ($type->countsAsSaved()) {
                $sum = $sum->plus($this->byType[$type->value]);
            }
        }

        return $sum;
    }

    public function savedPlan(): Money
    {
        return $this->saved()->plan();
    }
}

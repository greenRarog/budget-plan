<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Calendar\Day;

/** Полностью рассчитанный документ: по нему строятся экран, история, отчёты и PDF. */
final readonly class ComputedDocument
{
    /**
     * @param list<Receipt> $receipts
     * @param list<ComputedRow> $rows
     */
    public function __construct(
        public DocumentType $type,
        public Day $date,
        public array $receipts,
        public array $rows,
        public Totals $totals,
        public ActionsSummary $actions,
        public string $note,
    ) {
    }

    public function row(string $envelopeId): ?ComputedRow
    {
        foreach ($this->rows as $row) {
            if ($row->envelopeId === $envelopeId) {
                return $row;
            }
        }

        return null;
    }
}

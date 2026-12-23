<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Calendar\Day;

final readonly class DocumentInput
{
    /**
     * @param list<Receipt> $receipts
     * @param list<RowInput> $rows
     */
    public function __construct(
        public DocumentType $type,
        public Day $date,
        public array $receipts,
        public array $rows,
        public string $note = '',
    ) {
    }
}

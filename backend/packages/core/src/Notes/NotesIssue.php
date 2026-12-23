<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

final readonly class NotesIssue
{
    public function __construct(
        public NotesIssueCode $code,
        public ?string $envelopeId = null,
        public ?int $receiptIndex = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\BudgetState;

final readonly class CalculationResult
{
    /**
     * @param list<Violation> $violations
     * @param ?BudgetState $stateAfter новое состояние; есть только у документа без нарушений
     */
    public function __construct(
        public ComputedDocument $document,
        public array $violations,
        public ?BudgetState $stateAfter,
    ) {
    }

    public function isValid(): bool
    {
        return $this->violations === [];
    }

    public function has(ViolationCode $code): bool
    {
        return $this->find($code) !== null;
    }

    public function find(ViolationCode $code): ?Violation
    {
        foreach ($this->violations as $violation) {
            if ($violation->code === $code) {
                return $violation;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Codec;

use BudgetPlan\Core\Notes\NotesInput;
use BudgetPlan\Core\Sheet\DocumentInput;

/** Результат разбора формы документа. */
final readonly class ReadInput
{
    /**
     * @param list<InputError> $errors
     * @param array<string, mixed> $normalized форма в очищенном виде: её можно сохранить и открыть для правки
     */
    public function __construct(
        public ?DocumentInput $document,
        public ?NotesInput $notes,
        public array $errors,
        public array $normalized,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [] && $this->document !== null;
    }
}

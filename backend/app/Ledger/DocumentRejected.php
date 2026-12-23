<?php

namespace App\Ledger;

use RuntimeException;

/** Документ нельзя зафиксировать: ошибки в форме или нарушены правила бюджета. Ничего не записано. */
final class DocumentRejected extends RuntimeException
{
    /**
     * @param list<array{path: string, code: string}> $formErrors
     * @param list<array<string, mixed>> $violations
     */
    public function __construct(
        public readonly array $formErrors,
        public readonly array $violations,
    ) {
        parent::__construct('Документ не прошёл проверку.');
    }
}

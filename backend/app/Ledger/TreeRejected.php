<?php

namespace App\Ledger;

use RuntimeException;

/** Дерево конвертов не принято. */
final class TreeRejected extends RuntimeException
{
    /** @param list<array{code: string, nodeId: ?string}> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Дерево конвертов не прошло проверку.');
    }
}

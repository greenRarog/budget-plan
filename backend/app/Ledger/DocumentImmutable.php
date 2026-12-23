<?php

namespace App\Ledger;

use RuntimeException;

/** Менять и удалять можно только последний документ (R09). */
final class DocumentImmutable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Изменить или удалить можно только последний документ.');
    }
}

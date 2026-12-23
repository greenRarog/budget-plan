<?php

namespace App\Vault;

use RuntimeException;

/** Бюджет изменился с момента чтения: например, во второй вкладке. */
final class StateConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Бюджет изменился с момента чтения.');
    }
}

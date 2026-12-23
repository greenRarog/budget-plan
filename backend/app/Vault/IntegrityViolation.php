<?php

namespace App\Vault;

use RuntimeException;

/** Зашифрованная запись повреждена, подменена или принадлежит другому бюджету. */
final class IntegrityViolation extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Запись бюджета не прошла проверку целостности.');
    }
}

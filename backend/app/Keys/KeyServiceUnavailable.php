<?php

namespace App\Keys;

use RuntimeException;

/** Сервис ключей не ответил или отказал. Сообщение не содержит ни ключей, ни данных бюджета. */
final class KeyServiceUnavailable extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self('Сервис ключей недоступен: ' . $reason);
    }
}

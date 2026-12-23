<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Money;

use InvalidArgumentException;

final class MoneyParseException extends InvalidArgumentException
{
    public function __construct(public readonly MoneyParseError $error)
    {
        // Введённый текст в сообщение не попадает: суммы не должны оказаться в журналах.
        parent::__construct('Сумма не разобрана: ' . $error->value);
    }
}

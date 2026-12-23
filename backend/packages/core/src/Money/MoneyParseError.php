<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Money;

/** Причины отказа при разборе суммы. Значения общие для сервера и браузера. */
enum MoneyParseError: string
{
    case Empty = 'empty';
    case Format = 'format';
    case TooManyDecimals = 'too_many_decimals';
    case TooLarge = 'too_large';
    case Negative = 'negative';
}

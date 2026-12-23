<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Money;

/** Запись суммы по-русски: «12 300» или «12 300,50», разряды через неразрывный пробел. */
final class MoneyFormatter
{
    private const string GROUP_SEPARATOR = "\u{00A0}";
    private const string MINUS = "\u{2212}";

    public static function format(Money $money): string
    {
        $absolute = abs($money->kopecks);
        $rubles = (string) intdiv($absolute, Money::KOPECKS_IN_RUBLE);
        $kopecks = $absolute % Money::KOPECKS_IN_RUBLE;

        // Разбиваем на тройки справа налево. Разделитель многобайтовый, поэтому строку с ним не переворачиваем.
        $groups = array_reverse(array_map(strrev(...), str_split(strrev($rubles), 3)));
        $grouped = implode(self::GROUP_SEPARATOR, $groups);
        $text = $kopecks === 0 ? $grouped : $grouped . ',' . str_pad((string) $kopecks, 2, '0', STR_PAD_LEFT);

        return $money->isNegative() ? self::MINUS . $text : $text;
    }
}

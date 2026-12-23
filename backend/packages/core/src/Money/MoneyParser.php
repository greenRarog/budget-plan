<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Money;

/**
 * Разбор суммы, введённой человеком.
 *
 * Правила (F15): пробелы любого вида игнорируются; запятая и точка — только
 * десятичный разделитель; не более двух знаков после него, иначе отказ без
 * тихого округления; целая часть не длиннее десяти цифр.
 * Те же правила повторяет браузер, общая таблица примеров лежит в spec/money-input.json.
 */
final class MoneyParser
{
    public const int MAX_INTEGER_DIGITS = 10;

    public static function parse(string $input, bool $allowNegative = true): Money
    {
        if (!mb_check_encoding($input, 'UTF-8')) {
            throw new MoneyParseException(MoneyParseError::Format);
        }

        $compact = preg_replace('/[\s\p{Z}]+/u', '', $input);
        if ($compact === null) {
            throw new MoneyParseException(MoneyParseError::Format);
        }
        if ($compact === '') {
            throw new MoneyParseException(MoneyParseError::Empty);
        }
        if (preg_match('/^([+\-\x{2212}]?)([0-9]+)(?:[.,]([0-9]+))?$/u', $compact, $parts) !== 1) {
            throw new MoneyParseException(MoneyParseError::Format);
        }

        $fraction = $parts[3] ?? '';
        if (strlen($fraction) > 2) {
            throw new MoneyParseException(MoneyParseError::TooManyDecimals);
        }

        $integer = ltrim($parts[2], '0');
        if (strlen($integer) > self::MAX_INTEGER_DIGITS) {
            throw new MoneyParseException(MoneyParseError::TooLarge);
        }

        $kopecks = (int) ($integer === '' ? '0' : $integer) * Money::KOPECKS_IN_RUBLE
            + (int) str_pad($fraction, 2, '0');

        if ($parts[1] === '-' || $parts[1] === "\u{2212}") {
            $kopecks = -$kopecks;
        }
        if ($kopecks < 0 && !$allowNegative) {
            throw new MoneyParseException(MoneyParseError::Negative);
        }

        return Money::ofKopecks($kopecks);
    }
}

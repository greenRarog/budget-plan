<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Money\MoneyFormatter;
use BudgetPlan\Core\Money\MoneyParseError;
use BudgetPlan\Core\Money\MoneyParseException;
use BudgetPlan\Core\Money\MoneyParser;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Разбор и запись сумм (F15). Таблица примеров общая с браузером. */
final class MoneyTest extends TestCase
{
    private const string SPEC = __DIR__ . '/../../../../spec/money-input.json';

    /** @return iterable<string, array{string, ?int, ?string, bool}> */
    public static function specCases(): iterable
    {
        $spec = json_decode((string) file_get_contents(self::SPEC), true, flags: JSON_THROW_ON_ERROR);
        foreach (['cases' => true, 'nonNegativeCases' => false] as $group => $allowNegative) {
            foreach ($spec[$group] as $index => $case) {
                yield sprintf('%s #%d %s', $group, $index, json_encode($case['input'])) => [
                    $case['input'],
                    $case['kopecks'] ?? null,
                    $case['error'] ?? null,
                    $allowNegative,
                ];
            }
        }
    }

    #[DataProvider('specCases')]
    public function testParsesInputByTheSharedTable(string $input, ?int $kopecks, ?string $error, bool $allowNegative): void
    {
        try {
            $money = MoneyParser::parse($input, $allowNegative);
        } catch (MoneyParseException $exception) {
            self::assertSame($error, $exception->error->value);

            return;
        }
        self::assertNull($error, 'Ожидался отказ.');
        self::assertSame($kopecks, $money->kopecks);
    }

    public function testSharedTableIsNotEmpty(): void
    {
        self::assertGreaterThan(40, iterator_count(self::specCases()));
    }

    public function testInvalidEncodingIsRejected(): void
    {
        try {
            MoneyParser::parse("12\xFF");
            self::fail('Ожидался отказ.');
        } catch (MoneyParseException $exception) {
            self::assertSame(MoneyParseError::Format, $exception->error);
        }
    }

    public function testErrorMessageDoesNotRepeatTheInput(): void
    {
        try {
            MoneyParser::parse('48213 рублей');
            self::fail('Ожидался отказ.');
        } catch (MoneyParseException $exception) {
            self::assertStringNotContainsString('48213', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{int, string}> */
    public static function formatCases(): iterable
    {
        yield 'ноль' => [0, '0'];
        yield 'без копеек' => [1_230_000, "12\u{00A0}300"];
        yield 'с копейками' => [1_230_050, "12\u{00A0}300,50"];
        yield 'одна копейка' => [1, '0,01'];
        yield 'миллион' => [100_000_000, "1\u{00A0}000\u{00A0}000"];
        yield 'три цифры' => [50_000, '500'];
        yield 'минус' => [-200_000, "\u{2212}2\u{00A0}000"];
        yield 'минус копейки' => [-5, "\u{2212}0,05"];
    }

    #[DataProvider('formatCases')]
    public function testFormatsInRussian(int $kopecks, string $expected): void
    {
        self::assertSame($expected, MoneyFormatter::format(Money::ofKopecks($kopecks)));
    }

    public function testFormattedValueParsesBack(): void
    {
        foreach ([0, 1, 99, 100, 50_000, 1_230_050, -1_230_050, 999_999_999_999] as $kopecks) {
            $text = MoneyFormatter::format(Money::ofKopecks($kopecks));
            self::assertSame($kopecks, MoneyParser::parse($text)->kopecks);
        }
    }

    public function testArithmeticIsExactInKopecks(): void
    {
        // 0,10 + 0,20 = 0,30 ровно: двоичной плавающей точки нет.
        $sum = MoneyParser::parse('0,10')->plus(MoneyParser::parse('0,20'));
        self::assertSame(30, $sum->kopecks);
        self::assertSame(-70, $sum->minus(Money::ofRubles(1))->kopecks);
        self::assertSame(600, Money::sum(Money::ofRubles(1), Money::ofRubles(2), Money::ofRubles(3))->kopecks);
        self::assertSame(0, Money::ofRubles(-5)->positivePart()->kopecks);
        self::assertSame(500, Money::ofRubles(-5)->negativePart()->kopecks);
    }

    public function testOverflowIsAnErrorNotAFloat(): void
    {
        $this->expectException(OverflowException::class);
        Money::ofKopecks(PHP_INT_MAX)->plus(Money::ofKopecks(1));
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Money\Rounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Округление сверенного остатка до ближайших 100 ₽ (R06, C2, F03). */
final class RoundingTest extends TestCase
{
    /** @return iterable<string, array{int, int}> в копейках */
    public static function boundaries(): iterable
    {
        yield 'C2: 3 860 → 3 900' => [386_000, 390_000];
        yield 'C2: 3 749 → 3 700' => [374_900, 370_000];
        yield 'C2: 3 750 → 3 800' => [375_000, 380_000];
        yield '3 749,99 → 3 700' => [374_999, 370_000];
        yield '0 → 0' => [0, 0];
        yield '49,99 → 0' => [4_999, 0];
        yield '50 → 100' => [5_000, 10_000];
        yield '60 → 100 (C9)' => [6_000, 10_000];
        yield '100 → 100' => [10_000, 10_000];
        yield '300 → 300: прежний шаг 500 ₽ не действует' => [30_000, 30_000];
        yield '3 800 → 3 800: прежний шаг 500 ₽ не действует' => [380_000, 380_000];
        yield '100 500 → 100 500 (C13)' => [10_050_000, 10_050_000];
        yield '−2 000 → −2 000 (C10)' => [-200_000, -200_000];
        yield 'половина от нуля: −50 → −100' => [-5_000, -10_000];
        yield '−49,99 → 0' => [-4_999, 0];
        yield '−2 140 → −2 100' => [-214_000, -210_000];
    }

    #[DataProvider('boundaries')]
    public function testRoundsHalfAwayFromZero(int $exact, int $expected): void
    {
        self::assertSame($expected, Rounding::toNearestStep(Money::ofKopecks($exact))->kopecks);
    }

    public function testRoundedValueIsAMultipleOfStepAndNotFartherThanHalfStep(): void
    {
        for ($kopecks = -200_000; $kopecks <= 200_000; $kopecks += 37) {
            $rounded = Rounding::toNearestStep(Money::ofKopecks($kopecks));
            self::assertTrue($rounded->isMultipleOf(Rounding::STEP_KOPECKS));
            self::assertLessThanOrEqual(5_000, abs($rounded->kopecks - $kopecks));
            // Симметрия: округление −x равно минус округлению x.
            self::assertSame(-$rounded->kopecks, Rounding::toNearestStep(Money::ofKopecks(-$kopecks))->kopecks);
        }
    }
}

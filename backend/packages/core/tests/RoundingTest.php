<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Money\Rounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Округление сверенного остатка до ближайших 500 ₽ (R06, C2, F03). */
final class RoundingTest extends TestCase
{
    /** @return iterable<string, array{int, int}> в копейках */
    public static function boundaries(): iterable
    {
        yield 'C2: 3 800 → 4 000' => [380_000, 400_000];
        yield 'C2: 3 749 → 3 500' => [374_900, 350_000];
        yield 'C2: 3 750 → 4 000' => [375_000, 400_000];
        yield '3 749,99 → 3 500' => [374_999, 350_000];
        yield '0 → 0' => [0, 0];
        yield '249,99 → 0' => [24_999, 0];
        yield '250 → 500' => [25_000, 50_000];
        yield '300 → 500 (C9)' => [30_000, 50_000];
        yield '500 → 500' => [50_000, 50_000];
        yield '100 500 → 100 500 (C13)' => [10_050_000, 10_050_000];
        yield '−2 000 → −2 000 (C10)' => [-200_000, -200_000];
        yield 'половина от нуля: −250 → −500' => [-25_000, -50_000];
        yield '−249,99 → 0' => [-24_999, 0];
        yield '−2 100 → −2 000' => [-210_000, -200_000];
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
            self::assertLessThanOrEqual(25_000, abs($rounded->kopecks - $kopecks));
            // Симметрия: округление −x равно минус округлению x.
            self::assertSame(-$rounded->kopecks, Rounding::toNearestStep(Money::ofKopecks(-$kopecks))->kopecks);
        }
    }
}

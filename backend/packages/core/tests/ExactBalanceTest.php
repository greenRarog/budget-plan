<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\ViolationCode;
use BudgetPlan\Core\Tests\Support\Fixture as F;
use PHPUnit\Framework\TestCase;

/**
 * Плановый и точный остаток (F02): действия проверяются по точному,
 * в документе видны обе суммы.
 */
final class ExactBalanceTest extends TestCase
{
    public function testExactValueTravelsWithThePlan(): void
    {
        $state = F::state([F::env('main', bank: 4_000, bankExact: 3_800), F::env('a', cash: 2_500, cashExact: 2_300)]);

        $result = F::calc($state, DocumentType::Quick, [F::bankIncome(5_000)], [
            F::quickRow('main', plus: 2_000, transfer: 2_000),
            F::quickRow('a', plus: 3_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(6_000), $result->stateAfter?->envelope('main')?->bank->plan);
        self::assertEquals(F::rub(5_800), $result->stateAfter?->envelope('main')?->bank->exact);
        self::assertEquals(F::rub(5_500), $result->stateAfter?->envelope('a')?->cash->plan);
        self::assertEquals(F::rub(5_300), $result->stateAfter?->envelope('a')?->cash->exact);
    }

    public function testConfirmingARowKeepsItsExactValue(): void
    {
        $state = F::state([F::env('main'), F::env('a', cash: 2_500, cashExact: 2_300)]);

        $result = F::calc($state, DocumentType::Revision, [], [F::row('a')]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(2_300), $result->stateAfter?->envelope('a')?->cash->exact);
        self::assertTrue($result->document->totals->consumption()->isZero());
    }

    public function testEmptiedGoalWithdrawnToStorageShowsTheRealAmount(): void
    {
        // Цель: по плану 500, на деле 300. Изъять всё: по плану 500, фактически 300.
        $state = F::state([F::env('main', bank: 10_000), F::env('goal', bank: 500, bankExact: 300)]);

        $result = F::calc($state, DocumentType::Revision, [], [
            F::row('goal', withdrawals: [F::toStorage(500, Place::Bank)]),
        ]);

        self::assertTrue($result->isValid());
        $withdrawal = $result->document->row('goal')?->withdrawals[0];
        self::assertEquals(F::rub(500), $withdrawal?->plan);
        self::assertEquals(F::rub(300), $withdrawal?->actual);
        self::assertEquals(F::rub(300), $result->document->totals->withdrawnStorageActual);
        self::assertTrue($result->stateAfter?->envelope('goal')?->bank->isEmpty());
        // Основной счёт не затронут: расхождение ушло вместе с изъятием.
        self::assertEquals(F::rub(10_000), $result->stateAfter?->envelope('main')?->bank->exact);
    }

    public function testEmptiedGoalWithMoreMoneyThanPlannedGivesTheSurplusToTheMainAccount(): void
    {
        // Цель: по плану 500, на деле 700 (округление вниз). Перевести всю цель.
        $state = F::state([F::env('main', bank: 10_000), F::env('goal', bank: 500, bankExact: 700)]);

        $result = F::calc($state, DocumentType::Revision, [], [
            F::row('main', plus: 500, transfer: 500),
            F::row('goal', plus: -500, transfer: -500),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(-700), $result->document->actions->goalTransfers[0]->actual);
        self::assertEquals(F::rub(10_500), $result->stateAfter?->envelope('main')?->bank->plan);
        self::assertEquals(F::rub(10_700), $result->stateAfter?->envelope('main')?->bank->exact);
    }

    public function testEmptiedCashEnvelopeReportsRoundingDrift(): void
    {
        // Наличные: по плану 2 500, на деле 2 300. Всё переложили в другой конверт.
        $state = F::state([F::env('main'), F::env('a', cash: 2_500, cashExact: 2_300), F::env('b')]);

        $result = F::calc($state, DocumentType::Revision, [], [
            F::row('a', plus: -2_500),
            F::row('b', plus: 2_500),
        ]);

        self::assertTrue($result->isValid());
        self::assertTrue($result->document->row('a')?->cash->emptied);
        self::assertTrue($result->stateAfter?->envelope('a')?->cash->isEmpty());
        self::assertTrue($result->stateAfter?->envelope('a')?->canBeArchived());
        self::assertEquals(F::rub(200), $result->document->actions->cashRoundingDrift);
    }

    public function testEnvelopeWithSmallExactRemainderIsNotEmpty(): void
    {
        // 200 ₽ округляются до нуля, но конверт с ними архивировать нельзя.
        $state = F::state([F::env('main'), F::env('a')]);

        $result = F::calc($state, DocumentType::Revision, [], [F::row('a', bank: 200)]);

        self::assertTrue($result->isValid());
        $envelope = $result->stateAfter?->envelope('a');
        self::assertTrue($envelope?->bank->plan->isZero());
        self::assertEquals(F::rub(200), $envelope?->bank->exact);
        self::assertFalse($envelope?->canBeArchived());
    }

    public function testDriftOfAnEmptiedGoalCannotOverdrawTheMainAccount(): void
    {
        // Цель: по плану 500, на деле 300. Её переводят на вторую цель, на основном счёте 100.
        $state = F::state([
            F::env('main', bank: 0, bankExact: 100),
            F::env('goalA', bank: 500, bankExact: 300),
            F::env('goalB'),
        ]);

        $result = F::calc($state, DocumentType::Revision, [], [
            F::row('goalA', plus: -500, transfer: -500),
            F::row('goalB', plus: 500, transfer: 500),
        ]);

        // На вторую цель нужно перевести 500, а с первой пришло только 300.
        $violation = $result->find(ViolationCode::ExactInsufficient);
        self::assertSame('main', $violation?->envelopeId);
        self::assertSame(Place::Bank, $violation?->place);
    }
}

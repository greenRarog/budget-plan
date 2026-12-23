<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\ReconciliationStatus;
use BudgetPlan\Core\Sheet\ViolationCode;
use BudgetPlan\Core\Tests\Support\Fixture as F;
use PHPUnit\Framework\TestCase;

/**
 * Контрольные примеры из docs/calculations.md, которые проверяются одним документом.
 * Примеры на несколько документов (C5, C6, C13, C15, C16) — в AnalyticsTest.
 * Все значения вымышлены.
 */
final class ControlExamplesTest extends TestCase
{
    public function testC1MixedReceipts(): void
    {
        $state = F::state([F::env('main'), F::env('goal'), F::env('a'), F::env('b')]);
        $receipts = [F::bankIncome(30_000), F::cashIncome(5_000)];
        $rows = static fn (int $lastPlus): array => [
            F::row('main', plus: 20_000, transfer: 20_000, bank: 30_000),
            F::row('goal', plus: 5_000, transfer: 5_000),
            F::row('a', plus: 6_000),
            F::row('b', plus: $lastPlus),
        ];

        $result = F::calc($state, DocumentType::Full, $receipts, $rows(4_000));

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(35_000), $result->document->totals->income);
        self::assertTrue($result->document->totals->remaining()->isZero());
        // Нужно 10 000 наличными, 5 000 уже пришли наличными: снять только 5 000.
        self::assertEquals(F::rub(5_000), $result->document->actions->withdrawFromAtm());
        self::assertTrue($result->document->actions->depositToAtm()->isZero());
        self::assertEquals(F::rub(20_000), $result->document->actions->mainLeavePlan);
        self::assertEquals(F::rub(5_000), $result->document->actions->goalTransfers[0]->plan);
        self::assertEquals(F::rub(5_000), $result->stateAfter?->envelope('goal')?->bank->plan);

        // Распределено 34 500 или 35 500 — фиксация запрещена.
        $under = F::calc($state, DocumentType::Full, $receipts, $rows(3_500));
        self::assertEquals(F::rub(500), $under->find(ViolationCode::NotFullyDistributed)?->amount);
        self::assertNull($under->stateAfter);

        $over = F::calc($state, DocumentType::Full, $receipts, $rows(4_500));
        self::assertEquals(F::rub(-500), $over->find(ViolationCode::NotFullyDistributed)?->amount);
        self::assertNull($over->stateAfter);
    }

    public function testC2SalaryAlreadyOnTheCard(): void
    {
        $state = F::state([F::env('main', bank: 4_000), F::env('goal')]);

        // Видимый баланс 53 860 включает зарплату 50 000: до неё было 3 860, в плане 3 900.
        $result = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: 16_000, transfer: 16_000, bank: 53_860),
            F::row('goal', plus: 34_000, transfer: 34_000),
        ]);

        self::assertTrue($result->isValid());
        $main = $result->document->row('main');
        self::assertEquals(F::rub(3_860), $main?->bank->startExact);
        self::assertEquals(F::rub(3_900), $main?->bank->startPlan);
        // Поступление учтено один раз.
        self::assertEquals(F::rub(50_000), $result->document->totals->income);
        self::assertEquals(F::rub(50_000), $result->document->totals->distributed);

        // Округление не создаёт 40 ₽: вывести с основного счёта 3 900 нельзя, там 3 860.
        $drain = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: -3_900, transfer: -3_900, bank: 53_860),
            F::row('goal', plus: 53_900, transfer: 53_900),
        ]);
        $violation = $drain->find(ViolationCode::ExactInsufficient);
        self::assertSame('main', $violation?->envelopeId);
        self::assertSame(Place::Bank, $violation?->place);
        self::assertEquals(F::rub(3_860), $violation?->amount);
    }

    public function testC4ReuseOfCashInSheetTerms(): void
    {
        // Купюры подбираются на втором этапе; здесь проверяется арифметика листа.
        $state = F::state([F::env('main'), F::env('a', cash: 10_000), F::env('b'), F::env('c')]);

        $result = F::calc($state, DocumentType::Full, [F::bankIncome(13_000)], [
            F::row('main', bank: 13_000),
            F::row('a', transfer: 10_000),
            F::row('b', plus: 5_000),
            F::row('c', plus: 8_000),
        ]);

        self::assertTrue($result->isValid());
        // Не «внести 10 000 и снять 13 000», а снять 3 000 и перевести на цель 10 000.
        self::assertEquals(F::rub(3_000), $result->document->actions->withdrawFromAtm());
        self::assertTrue($result->document->actions->depositToAtm()->isZero());
        self::assertSame('a', $result->document->actions->goalTransfers[0]->envelopeId);
        self::assertEquals(F::rub(10_000), $result->document->actions->goalTransfers[0]->plan);
        self::assertEquals(F::rub(0), $result->stateAfter?->envelope('a')?->cash->plan);
        self::assertEquals(F::rub(10_000), $result->stateAfter?->envelope('a')?->bank->plan);
        self::assertEquals(F::rub(0), $result->document->actions->mainLeavePlan);
    }

    public function testC7RevisionMovesMoneyWithoutIncome(): void
    {
        $state = F::state([F::env('reserve', cash: 8_000, type: EnvelopeType::Reserve), F::env('empty')], main: null);

        $result = F::calc($state, DocumentType::Revision, [], [
            F::row('reserve', plus: -3_000),
            F::row('empty', plus: 3_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(5_000), $result->stateAfter?->envelope('reserve')?->cash->plan);
        self::assertEquals(F::rub(3_000), $result->stateAfter?->envelope('empty')?->cash->plan);
        self::assertTrue($result->document->totals->income->isZero());
        self::assertTrue($result->document->actions->atmNet->isZero());

        // Перевести 9 000 из 8 000 нельзя.
        $tooMuch = F::calc($state, DocumentType::Revision, [], [
            F::row('reserve', plus: -9_000),
            F::row('empty', plus: 9_000),
        ]);
        $violation = $tooMuch->find(ViolationCode::PlanBelowZero);
        self::assertSame('reserve', $violation?->envelopeId);
        self::assertEquals(F::rub(8_000), $violation?->amount);
    }

    public function testC8RoundingAndFeasibility(): void
    {
        $state = F::state([F::env('main', bank: 4_000), F::env('goal'), F::env('a')]);

        $result = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: 16_000, transfer: 16_000, bank: 53_860),
            F::row('goal', plus: 24_000, transfer: 24_000),
            F::row('a', plus: 10_000),
        ]);

        self::assertTrue($result->isValid());
        $actions = $result->document->actions;
        self::assertEquals(F::rub(24_000), $actions->goalTransfers[0]->plan);
        self::assertEquals(F::rub(10_000), $actions->withdrawFromAtm());
        // До дохода 3 860, в плане 3 900. На счёте по плану 19 900, фактически 19 860.
        self::assertEquals(F::rub(19_900), $actions->mainLeavePlan);
        self::assertEquals(F::rub(19_860), $actions->mainLeaveExact);
        self::assertTrue($actions->mainBalanceVerified);
    }

    public function testC9RoundingOfTwoSmallGoals(): void
    {
        $state = F::state([F::env('main', bank: 10_000), F::env('goalA'), F::env('goalB')]);
        $revision = static fn (int $release) => F::calc($state, DocumentType::Revision, [], [
            F::row('main', plus: $release, transfer: $release),
            F::row('goalA', plus: -$release, transfer: -$release, bank: 60),
            F::row('goalB', bank: 60),
        ]);

        // Две цели по 60 дают в плане 100 и 100.
        $none = $revision(0);
        self::assertEquals(F::rub(100), $none->stateAfter?->envelope('goalA')?->bank->plan);
        self::assertEquals(F::rub(60), $none->stateAfter?->envelope('goalA')?->bank->exact);
        self::assertEquals(F::rub(100), $none->stateAfter?->envelope('goalB')?->bank->plan);

        // Перевод 80 с цели отклоняется: доступно 60.
        $partial = $revision(80);
        $violation = $partial->find(ViolationCode::ExactInsufficient);
        self::assertSame('goalA', $violation?->envelopeId);
        self::assertEquals(F::rub(60), $violation?->amount);

        // Перевод всей цели списывает по плану 100 и показывает действие на 60.
        $whole = $revision(100);
        self::assertTrue($whole->isValid());
        $transfer = $whole->document->actions->goalTransfers[0];
        self::assertEquals(F::rub(-100), $transfer->plan);
        self::assertEquals(F::rub(-60), $transfer->actual);
        $goal = $whole->stateAfter?->envelope('goalA');
        self::assertTrue($goal?->bank->isEmpty());
        // Основной счёт получил по плану 100, на деле 60.
        self::assertEquals(F::rub(10_100), $whole->stateAfter?->envelope('main')?->bank->plan);
        self::assertEquals(F::rub(10_060), $whole->stateAfter?->envelope('main')?->bank->exact);
    }

    public function testC10SalaryPartlySpentBeforeTheSheet(): void
    {
        $state = F::state([F::env('main', bank: 1_000), F::env('goal')]);

        // По учёту 1 000, зачислено 50 000, видно 48 000: до дохода −2 000.
        $result = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: 22_000, transfer: 22_000, bank: 48_000),
            F::row('goal', plus: 28_000, transfer: 28_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(-2_000), $result->document->row('main')?->bank->startPlan);
        self::assertEquals(F::rub(3_000), $result->document->totals->consumption());
        // Итог 20 000 совпадает с фактом: 48 000 − 28 000.
        self::assertEquals(F::rub(20_000), $result->document->actions->mainLeavePlan);
        self::assertEquals(F::rub(20_000), $result->document->actions->mainLeaveExact);

        // Минус до дохода обязан быть закрыт этим же документом.
        $uncovered = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: 1_000, transfer: 1_000, bank: 48_000),
            F::row('goal', plus: 49_000, transfer: 49_000),
        ]);
        self::assertSame('main', $uncovered->find(ViolationCode::PlanBelowZero)?->envelopeId);
    }

    public function testC11IncomeNotAMultipleOfStep(): void
    {
        $state = F::state([F::env('main'), F::env('goal'), F::env('a')]);

        $result = F::calc($state, DocumentType::Full, [F::bankIncome(12_350)], [
            F::row('main', plus: 350, transfer: 350, bank: 12_350),
            F::row('goal', plus: 5_000, transfer: 5_000),
            F::row('a', plus: 7_000),
        ]);
        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(7_000), $result->document->actions->withdrawFromAtm());
        self::assertEquals(F::rub(350), $result->document->actions->mainLeavePlan);

        // Сумма, кратная 100 ₽, наличными раскладывается: прежний шаг 500 ₽ не действует.
        $hundreds = F::calc($state, DocumentType::Full, [F::bankIncome(12_350)], [
            F::row('main', plus: 50, transfer: 50, bank: 12_350),
            F::row('goal', plus: 5_000, transfer: 5_000),
            F::row('a', plus: 7_300),
        ]);
        self::assertTrue($hundreds->isValid());
        self::assertEquals(F::rub(7_300), $hundreds->document->actions->withdrawFromAtm());

        // Разложить наличными 7 350 нельзя.
        $odd = F::calc($state, DocumentType::Full, [F::bankIncome(12_350)], [
            F::row('main', bank: 12_350),
            F::row('goal', plus: 5_000, transfer: 5_000),
            F::row('a', plus: 7_350),
        ]);
        self::assertSame('a', $odd->find(ViolationCode::CashNotMultipleOfStep)?->envelopeId);
        self::assertTrue($odd->has(ViolationCode::AtmNotMultipleOfStep));
    }

    public function testC17RowAsOnThePaperSheet(): void
    {
        $state = F::state([F::env('main'), F::env('a', cash: 2_500, bank: 3_000)]);

        $result = F::calc($state, DocumentType::Full, [F::bankIncome(4_000)], [
            F::row('main', bank: 4_000),
            F::row('a', plus: 4_000, transfer: 3_000),
        ]);

        self::assertTrue($result->isValid());
        $row = $result->document->row('a');
        self::assertEquals(F::rub(6_500), $row?->sum());
        self::assertEquals(F::rub(3_500), $row?->cash->endPlan);
        self::assertEquals(F::rub(6_000), $row?->bank->endPlan);
    }

    public function testC18ReserveTogetherWithIncome(): void
    {
        $state = F::state([
            F::env('main'),
            F::env('reserve', cash: 5_000, type: EnvelopeType::Reserve),
            F::env('a'),
        ]);

        // Доход 40 000, из резерва берётся 5 000: остальным достаётся 45 000.
        $result = F::calc($state, DocumentType::Full, [F::bankIncome(40_000)], [
            F::row('main', plus: 20_000, transfer: 20_000, bank: 40_000),
            F::row('reserve', plus: -5_000),
            F::row('a', plus: 25_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(40_000), $result->document->totals->distributed);
        self::assertTrue($result->document->totals->remaining()->isZero());
        // Из банкомата нужно 20 000: ещё 5 000 наличными пришли из резерва.
        self::assertEquals(F::rub(20_000), $result->document->actions->withdrawFromAtm());
        self::assertTrue($result->stateAfter?->envelope('reserve')?->cash->isEmpty());
    }

    public function testC18ReserveKeptInTheBank(): void
    {
        $state = F::state([
            F::env('main'),
            F::env('reserve', bank: 5_000, type: EnvelopeType::Reserve),
            F::env('a'),
        ]);

        $result = F::calc($state, DocumentType::Full, [F::bankIncome(40_000)], [
            F::row('main', plus: 20_000, transfer: 20_000, bank: 40_000),
            F::row('reserve', plus: -5_000, transfer: -5_000),
            F::row('a', plus: 25_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(25_000), $result->document->actions->withdrawFromAtm());
        self::assertEquals(F::rub(-5_000), $result->document->actions->goalTransfers[0]->plan);
        self::assertTrue($result->stateAfter?->envelope('reserve')?->bank->isEmpty());
    }

    public function testC19OverspendIsNotEnteredAsADebt(): void
    {
        $state = F::state([F::env('main', bank: 10_000), F::env('a')]);

        // Ввести остаток −4 000 нельзя: долги запрещены.
        $debt = F::calc($state, DocumentType::Full, [F::bankIncome(10_000)], [
            F::row('main', bank: 16_000),
            F::row('a', plus: 10_000, transfer: 10_000, bank: -4_000),
        ]);
        $violation = $debt->find(ViolationCode::NegativeBalanceEntered);
        self::assertSame('a', $violation?->envelopeId);
        self::assertSame(Place::Bank, $violation?->place);
        self::assertNull($debt->stateAfter);

        // Перерасход виден на основном счёте: по учёту 10 000, до дохода осталось 6 000.
        $result = F::calc($state, DocumentType::Full, [F::bankIncome(10_000)], [
            F::row('main', bank: 16_000),
            F::row('a', plus: 10_000, transfer: 10_000, bank: 0),
        ]);
        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(-4_000), $result->document->row('main')?->bank->differencePlan());
        self::assertEquals(F::rub(4_000), $result->document->totals->consumption());
        self::assertEquals(F::rub(10_000), $result->stateAfter?->envelope('a')?->bank->plan);
        self::assertTrue($result->stateAfter?->envelope('a')?->cash->isEmpty());
    }

    public function testC20WithdrawOnlyWhatIsNeededInCash(): void
    {
        $state = F::state([F::env('main'), F::env('second'), F::env('third')]);

        $result = F::calc($state, DocumentType::Full, [F::bankIncome(60_000)], [
            F::row('main', plus: 20_000, transfer: 20_000, bank: 60_000),
            F::row('second', plus: 10_000),
            F::row('third', plus: 30_000, transfer: 25_000),
        ]);

        self::assertTrue($result->isValid());
        $actions = $result->document->actions;
        // Не «снять 60 000 и внести 45 000», а снять 15 000 и перевести 25 000.
        self::assertEquals(F::rub(15_000), $actions->withdrawFromAtm());
        self::assertTrue($actions->depositToAtm()->isZero());
        self::assertCount(1, $actions->goalTransfers);
        self::assertSame('third', $actions->goalTransfers[0]->envelopeId);
        self::assertEquals(F::rub(25_000), $actions->goalTransfers[0]->plan);
        self::assertEquals(F::rub(20_000), $actions->mainLeavePlan);
        self::assertEquals(F::rub(5_000), $result->stateAfter?->envelope('third')?->cash->plan);
    }

    public function testUntouchedRowKeepsItsBalanceAndReconciliationDate(): void
    {
        // F04: «не сверял» не обновляет дату сверки и не участвует в оценке расхода.
        $state = F::state([F::env('main'), F::env('a', cash: 3_000), F::env('b', cash: 2_000)]);

        $result = F::calc($state, DocumentType::Revision, [], [
            F::row('main'),
            F::row('a', cash: 1_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertSame(ReconciliationStatus::Skipped, $result->document->row('b')?->cash->status);
        self::assertSame(F::PREVIOUS, $result->stateAfter?->envelope('b')?->cash->reconciledOn?->iso);
        self::assertSame(F::TODAY, $result->stateAfter?->envelope('a')?->cash->reconciledOn?->iso);
        self::assertEquals(F::rub(2_000), $result->document->totals->consumption());
        self::assertSame(2, $result->document->totals->skippedPlaces);
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\Receipt;
use BudgetPlan\Core\Sheet\ViolationCode;
use BudgetPlan\Core\Sheet\Withdrawal;
use BudgetPlan\Core\Sheet\WithdrawalKind;
use BudgetPlan\Core\Tests\Support\Fixture as F;
use PHPUnit\Framework\TestCase;

/** Что нельзя зафиксировать: виды документов (F06), даты (F08), долги (R03), изъятия (R07). */
final class ValidationTest extends TestCase
{
    public function testFirstDocumentMustBeTheInitialRevision(): void
    {
        $empty = F::emptyState('main', 'a');

        $full = F::calc($empty, DocumentType::Full, [F::cashIncome(1_000)], [F::row('a', plus: 1_000)]);
        self::assertTrue($full->has(ViolationCode::FirstMustBeInitial));

        $initial = F::calc($empty, DocumentType::Initial, [], [F::row('main', bank: 12_340), F::row('a', cash: 2_360)]);
        self::assertTrue($initial->isValid());
        // Начальные остатки — не доход, не приход и не расход. По плану 12 300 + 2 400.
        self::assertEquals(F::rub(14_700), $initial->document->totals->initialBalance);
        self::assertTrue($initial->document->totals->income->isZero());
        self::assertTrue($initial->document->totals->unaccountedInflow()->isZero());
        self::assertTrue($initial->document->totals->consumption()->isZero());
        // Округлённое и точное значения хранятся рядом.
        self::assertEquals(F::rub(2_400), $initial->stateAfter?->envelope('a')?->cash->plan);
        self::assertEquals(F::rub(2_360), $initial->stateAfter?->envelope('a')?->cash->exact);
        self::assertEquals(F::rub(12_300), $initial->stateAfter?->envelope('main')?->bank->plan);
        self::assertEquals(F::rub(12_340), $initial->stateAfter?->envelope('main')?->bank->exact);
        self::assertSame(F::TODAY, $initial->stateAfter?->lastDocumentDate?->iso);
    }

    public function testInitialRevisionOnlyEntersBalances(): void
    {
        $empty = F::emptyState('main', 'a');

        $withIncome = F::calc($empty, DocumentType::Initial, [F::cashIncome(1_000)], [F::row('a', plus: 1_000)]);
        self::assertSame('receipt', $withIncome->find(ViolationCode::OperationNotAllowed)?->detail);

        $withMovement = F::calc($empty, DocumentType::Initial, [], [F::row('a', cash: 1_000, transfer: 1_000)]);
        self::assertSame('movement', $withMovement->find(ViolationCode::OperationNotAllowed)?->detail);

        $second = F::calc(F::state([F::env('main')]), DocumentType::Initial, [], [F::row('main', bank: 500)]);
        self::assertTrue($second->has(ViolationCode::InitialNotFirst));
    }

    public function testDateCannotGoBackOrIntoTheFuture(): void
    {
        $state = F::state([F::env('main'), F::env('a', cash: 1_000)], last: '2026-02-10');
        $revision = static fn (string $date) => F::calc($state, DocumentType::Revision, [], [], $date, '2026-02-15');

        self::assertTrue($revision('2026-01-25')->has(ViolationCode::DateBeforePrevious));
        self::assertTrue($revision('2026-02-16')->has(ViolationCode::DateInFuture));
        // Два документа одного дня допустимы, как и сегодняшний.
        self::assertTrue($revision('2026-02-10')->isValid());
        self::assertTrue($revision('2026-02-15')->isValid());
    }

    public function testRevisionTakesNoIncomeButAcceptsReturnFromStorage(): void
    {
        $state = F::state([F::env('main'), F::env('a')]);

        $income = F::calc($state, DocumentType::Revision, [F::cashIncome(1_000)], [F::row('a', plus: 1_000)]);
        self::assertSame('income', $income->find(ViolationCode::OperationNotAllowed)?->detail);

        $return = F::calc($state, DocumentType::Revision, [F::storageReturn(4_000)], [F::row('a', plus: 4_000)]);
        self::assertTrue($return->isValid());
        self::assertTrue($return->document->totals->income->isZero());
        self::assertEquals(F::rub(4_000), $return->document->totals->storageReturns);
    }

    public function testFullAndQuickNeedAReceipt(): void
    {
        $state = F::state([F::env('main'), F::env('a', cash: 1_000)]);

        self::assertTrue(F::calc($state, DocumentType::Full, [], [])->has(ViolationCode::ReceiptRequired));
        self::assertTrue(F::calc($state, DocumentType::Quick, [], [])->has(ViolationCode::ReceiptRequired));

        $zero = [new Receipt('Работа', Money::zero(), Place::Bank)];
        self::assertTrue(F::calc($state, DocumentType::Quick, $zero, [])->has(ViolationCode::ReceiptNotPositive));
    }

    public function testQuickOnlyTopsUp(): void
    {
        $state = F::state([F::env('main'), F::env('a', cash: 5_000, bank: 5_000), F::env('b', cash: 2_000)]);
        $quick = static fn (array $rows) => F::calc($state, DocumentType::Quick, [F::cashIncome(3_000)], $rows);

        $ok = $quick([F::quickRow('a', plus: 3_000, transfer: 1_000)]);
        self::assertTrue($ok->isValid());
        self::assertCount(1, $ok->document->rows);
        self::assertEquals(F::rub(7_000), $ok->stateAfter?->envelope('a')?->cash->plan);
        self::assertEquals(F::rub(6_000), $ok->stateAfter?->envelope('a')?->bank->plan);
        // Остальные конверты не тронуты и не считаются сверенными заново.
        self::assertEquals(F::rub(2_000), $ok->stateAfter?->envelope('b')?->cash->plan);
        self::assertSame(F::PREVIOUS, $ok->stateAfter?->envelope('a')?->cash->reconciledOn?->iso);

        $reconciled = $quick([F::row('a', plus: 3_000, cash: 4_000)]);
        self::assertSame('reconciliation', $reconciled->find(ViolationCode::OperationNotAllowed)?->detail);

        $withdrawal = $quick([F::row('a', plus: 3_000, withdrawals: [F::toStorage(1_000)], skipped: true)]);
        self::assertSame('withdrawal', $withdrawal->find(ViolationCode::OperationNotAllowed)?->detail);

        // Отрицательный плюс, возврат из банка и перенос больше плюса уменьшают место: это уже ревизия.
        foreach ([[-1_000, 0], [3_000, -1_000], [3_000, 4_000]] as [$plus, $transfer]) {
            $decrease = $quick([F::quickRow('a', $plus, $transfer), F::quickRow('b', 3_000 - $plus)]);
            self::assertSame('decrease', $decrease->find(ViolationCode::OperationNotAllowed)?->detail);
        }
    }

    public function testUnknownAndDuplicateRowsAreRejected(): void
    {
        $state = F::state([F::env('main'), F::env('a')]);

        $unknown = F::calc($state, DocumentType::Revision, [], [F::row('ghost')]);
        self::assertSame('ghost', $unknown->find(ViolationCode::UnknownEnvelope)?->envelopeId);

        $duplicate = F::calc($state, DocumentType::Revision, [], [F::row('a'), F::row('a')]);
        self::assertSame('a', $duplicate->find(ViolationCode::DuplicateRow)?->envelopeId);
    }

    public function testNegativeBalanceCannotBeEnteredAnywhere(): void
    {
        $state = F::state([F::env('main', bank: 1_000), F::env('a', cash: 1_000)]);

        $cash = F::calc($state, DocumentType::Revision, [], [F::row('a', cash: -500)]);
        self::assertSame(Place::Cash, $cash->find(ViolationCode::NegativeBalanceEntered)?->place);

        $main = F::calc($state, DocumentType::Revision, [], [F::row('main', bank: -1)]);
        self::assertSame('main', $main->find(ViolationCode::NegativeBalanceEntered)?->envelopeId);
    }

    public function testNoPlaceMayEndBelowZero(): void
    {
        $state = F::state([F::env('main', bank: 2_000), F::env('a', cash: 1_000, bank: 3_000)]);

        // Перенос больше суммы строки уводит наличные в минус.
        $cash = F::calc($state, DocumentType::Revision, [], [F::row('a', transfer: 1_500)]);
        self::assertSame(Place::Cash, $cash->find(ViolationCode::PlanBelowZero)?->place);

        // Вернуть из банка больше, чем там есть.
        $bank = F::calc($state, DocumentType::Revision, [], [F::row('a', transfer: -3_500)]);
        self::assertSame(Place::Bank, $bank->find(ViolationCode::PlanBelowZero)?->place);
        self::assertEquals(F::rub(3_000), $bank->find(ViolationCode::PlanBelowZero)?->amount);

        // Изъять больше, чем есть.
        $withdrawal = F::calc($state, DocumentType::Revision, [], [F::row('a', withdrawals: [F::toTarget(1_500)])]);
        self::assertSame(Place::Cash, $withdrawal->find(ViolationCode::PlanBelowZero)?->place);
    }

    public function testWithdrawalNeedsAmountAndPurpose(): void
    {
        $state = F::state([F::env('main'), F::env('a', cash: 5_000)]);
        $bad = [
            new Withdrawal(Place::Cash, Money::zero(), WithdrawalKind::Storage, 'Сейф'),
            new Withdrawal(Place::Cash, F::rub(500), WithdrawalKind::TargetExpense, '  '),
        ];

        $result = F::calc($state, DocumentType::Revision, [], [F::row('a', withdrawals: $bad)]);

        self::assertTrue($result->has(ViolationCode::WithdrawalNotPositive));
        self::assertTrue($result->has(ViolationCode::WithdrawalPurposeRequired));
    }

    public function testUndistributedPartOfIncomeGoesOutAsAWithdrawalWithPurpose(): void
    {
        // R05, F01: пришло 50 000, по конвертам раскладывают 45 000, 5 000 оформляют изъятием.
        $state = F::state([F::env('main', bank: 4_000), F::env('a')]);

        $result = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: 21_000, transfer: 21_000, bank: 54_000, withdrawals: [F::toTarget(5_000, Place::Bank)]),
            F::row('a', plus: 29_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(50_000), $result->document->totals->income);
        self::assertEquals(F::rub(5_000), $result->document->totals->withdrawnTargetPlan);
        // После исполнения на счёте ровно план: 4 000 + 21 000 − 5 000.
        self::assertEquals(F::rub(20_000), $result->document->actions->mainLeavePlan);
        self::assertEquals(F::rub(20_000), $result->document->actions->mainLeaveExact);
    }

    public function testBankMoneyNeedsAMainEnvelope(): void
    {
        $state = F::state([F::env('a'), F::env('b')], main: null);

        $bankIncome = F::calc($state, DocumentType::Full, [F::bankIncome(1_000)], [F::row('a', plus: 1_000)]);
        self::assertTrue($bankIncome->has(ViolationCode::MainEnvelopeRequired));

        // Бюджет только из наличных обходится без основного конверта.
        $cashOnly = F::calc($state, DocumentType::Full, [F::cashIncome(1_000)], [F::row('a', plus: 1_000)]);
        self::assertTrue($cashOnly->isValid());
        self::assertNull($cashOnly->document->actions->mainLeavePlan);
        self::assertTrue($cashOnly->document->actions->atmNet->isZero());
    }

    public function testCashReceiptNotAMultipleOfStepMustBeHandledExplicitly(): void
    {
        // F14: пришло 5 350 наличными. 50 нельзя разложить купюрами, их оформляют изъятием.
        $state = F::state([F::env('a'), F::env('b')], main: null);

        $silent = F::calc($state, DocumentType::Full, [F::cashIncome(5_350)], [F::row('a', plus: 5_350)]);
        self::assertTrue($silent->has(ViolationCode::CashNotMultipleOfStep));

        $explicit = F::calc($state, DocumentType::Full, [F::cashIncome(5_350)], [
            F::row('a', plus: 5_350, withdrawals: [F::toTarget(50)]),
        ]);
        self::assertTrue($explicit->isValid());
        self::assertEquals(F::rub(5_300), $explicit->stateAfter?->envelope('a')?->cash->plan);

        // Сумма, кратная 100 ₽, раскладывается без изъятия.
        $hundreds = F::calc($state, DocumentType::Full, [F::cashIncome(5_300)], [F::row('a', plus: 5_300)]);
        self::assertTrue($hundreds->isValid());
    }

    public function testDepositIsSuggestedWhenCashGoesToTheBank(): void
    {
        // Наличный доход 10 000 целиком уходит на банковскую цель: внести 10 000.
        $state = F::state([F::env('main'), F::env('goal')]);

        $result = F::calc($state, DocumentType::Full, [F::cashIncome(10_000)], [
            F::row('goal', plus: 10_000, transfer: 10_000),
        ]);

        self::assertTrue($result->isValid());
        self::assertEquals(F::rub(10_000), $result->document->actions->depositToAtm());
        self::assertTrue($result->document->actions->withdrawFromAtm()->isZero());
        // Основной счёт не сверялся: проверка по фактическому балансу не выполнена (F36).
        self::assertFalse($result->document->actions->mainBalanceVerified);
    }
}

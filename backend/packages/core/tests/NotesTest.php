<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Actions\ActionKind;
use BudgetPlan\Core\Actions\ActionPlanner;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Notes\ChangeTable;
use BudgetPlan\Core\Notes\Denomination;
use BudgetPlan\Core\Notes\Notes;
use BudgetPlan\Core\Notes\NotesInput;
use BudgetPlan\Core\Notes\NotesIssueCode;
use BudgetPlan\Core\Notes\NotesPlanner;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\SheetCalculator;
use BudgetPlan\Core\Tests\Support\Fixture as F;
use BudgetPlan\Core\Tests\Support\RandomSheets;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Купюры и список действий (R08, F13, F14). Примеры C3, C4, C12. Все значения вымышлены. */
final class NotesTest extends TestCase
{
    private const array WITHOUT_2000 = [Denomination::R5000, Denomination::R1000, Denomination::R500];

    public function testC3FiveEnvelopesByOneThousand(): void
    {
        $state = F::state([F::env('main'), F::env('a'), F::env('b'), F::env('c'), F::env('d'), F::env('e')]);
        $document = F::calc($state, DocumentType::Full, [F::bankIncome(5_000)], [
            F::row('main', bank: 5_000),
            F::row('a', plus: 1_000),
            F::row('b', plus: 1_000),
            F::row('c', plus: 1_000),
            F::row('d', plus: 1_000),
            F::row('e', plus: 1_000),
        ])->document;

        // Номиналы 500, 1 000 и 5 000: достаточно пяти купюр по 1 000.
        $plan = NotesPlanner::plan($document, new NotesInput(self::WITHOUT_2000));
        self::assertSame([1000 => 5], $plan->atmWithdraw->counts);
        self::assertEquals(F::rub(5_000), $plan->atmWithdrawAmount);
        self::assertNull($plan->exchange);
        self::assertSame([], $plan->issues);
        foreach (['a', 'b', 'c', 'd', 'e'] as $id) {
            // Сумма по номиналам совпадает и по строке, и по банкомату.
            self::assertSame([1000 => 1], $plan->row($id)?->putInNew->counts);
        }

        // Доступна только купюра 5 000: нужен размен.
        $onlyLarge = NotesPlanner::plan($document, new NotesInput([Denomination::R5000]));
        self::assertSame([5000 => 1], $onlyLarge->atmWithdraw->counts);
        self::assertTrue($onlyLarge->has(NotesIssueCode::ExchangeNeeded));
        self::assertSame([5000 => 1], $onlyLarge->exchange?->give?->counts);
        self::assertSame([1000 => 5], $onlyLarge->exchange?->receive->counts);
        self::assertSame([1000 => 1], $onlyLarge->row('c')?->putInNew->counts);
    }

    /** C4 и C12: из первого конверта высвобождаются две купюры по 5 000, его деньги уходят на банковскую цель. */
    private static function reuseDocument(int $second, int $third): \BudgetPlan\Core\Sheet\ComputedDocument
    {
        $state = F::state([F::env('main'), F::env('a', cash: 10_000), F::env('b'), F::env('c')]);
        $result = F::calc($state, DocumentType::Full, [F::bankIncome(13_000)], [
            F::row('main', bank: 13_000),
            F::row('a', transfer: 10_000),
            F::row('b', plus: $second),
            F::row('c', plus: $third),
        ]);
        self::assertTrue($result->isValid());

        return $result->document;
    }

    public function testC4ReuseOfReleasedNotes(): void
    {
        $document = self::reuseDocument(5_000, 8_000);
        $released = ['a' => Notes::of([5000 => 2])];

        $plan = ActionPlanner::plan($document, new NotesInput(self::WITHOUT_2000, $released));

        // Обе высвобожденные купюры идут в дело: вносить ничего не нужно.
        self::assertTrue($plan->notes->atmDeposit->isEmpty());
        self::assertSame([], $plan->of(ActionKind::DepositCash));
        // Снять 3 000 тремя тысячными, а не 13 000.
        self::assertEquals(F::rub(3_000), $plan->notes->atmWithdrawAmount);
        self::assertSame([1000 => 3], $plan->notes->atmWithdraw->counts);
        self::assertSame([5000 => 1], $plan->notes->row('b')?->putInExisting->counts);
        self::assertSame([5000 => 1], $plan->notes->row('c')?->putInExisting->counts);
        self::assertSame([1000 => 3], $plan->notes->row('c')?->putInNew->counts);
        // Перевести на цель первого конверта 10 000.
        $transfer = $plan->of(ActionKind::TransferToGoal)[0];
        self::assertSame('a', $transfer->envelopeId);
        self::assertEquals(F::rub(10_000), $transfer->plan);
        self::assertTrue($plan->matchesSheet);
        self::assertSame([], $plan->notes->issues);

        // С купюрой 2 000 те же 3 000 выдаются двумя купюрами.
        $default = NotesPlanner::plan($document, new NotesInput(Denomination::descending(), $released));
        self::assertSame([2000 => 1, 1000 => 1], $default->atmWithdraw->counts);
    }

    public function testC12PartialReuse(): void
    {
        $document = self::reuseDocument(4_000, 9_000);

        $plan = ActionPlanner::plan($document, new NotesInput(Denomination::descending(), ['a' => Notes::of([5000 => 2])]));

        // Одна купюра идёт во второй конверт, вторая вносится.
        self::assertTrue($plan->notes->row('b')?->putInExisting->isEmpty());
        self::assertSame([5000 => 1], $plan->notes->row('c')?->putInExisting->counts);
        self::assertSame([5000 => 1], $plan->notes->atmDeposit->counts);
        // Внести 5 000, снять 8 000, чистое снятие 3 000.
        self::assertEquals(F::rub(8_000), $plan->notes->atmWithdrawAmount);
        self::assertEquals(F::rub(3_000), $document->actions->atmNet);
        self::assertTrue($plan->matchesSheet);
        // Банк: 13 000 + 5 000 − 10 000 − 8 000 = 0.
        self::assertEquals(F::rub(0), $document->actions->mainLeavePlan);

        // Порядок шагов: сначала всё, что приходит на счёт, затем всё, что уходит.
        self::assertSame(
            [
                ActionKind::TakeFromEnvelope,
                ActionKind::DepositCash,
                ActionKind::WithdrawCash,
                ActionKind::TransferToGoal,
                ActionKind::PutIntoEnvelope,
                ActionKind::PutIntoEnvelope,
                ActionKind::LeaveOnMain,
            ],
            array_map(static fn ($action) => $action->kind, $plan->actions),
        );
    }

    public function testThreeNotesOf2000BeatOneOf5000(): void
    {
        // В конверт нужно 6 000. Высвобождены 5 000 и три по 2 000: внести меньше, если положить три по 2 000.
        $state = F::state([F::env('main'), F::env('a', cash: 11_000), F::env('b')]);
        $document = F::calc($state, DocumentType::Revision, [], [
            F::row('main', plus: 5_000, transfer: 5_000),
            F::row('a', plus: -11_000),
            F::row('b', plus: 6_000),
        ])->document;

        $plan = NotesPlanner::plan($document, new NotesInput(
            Denomination::descending(),
            ['a' => Notes::of([5000 => 1, 2000 => 3])],
        ));

        self::assertSame([2000 => 3], $plan->row('b')?->putInExisting->counts);
        self::assertSame([5000 => 1], $plan->atmDeposit->counts);
        self::assertTrue($plan->atmWithdraw->isEmpty());
        self::assertTrue($plan->atmWithdrawAmount->isZero());
    }

    public function testCashReceiptNotesAreUsedBeforeTheAtm(): void
    {
        // C1 с купюрами (F14): 5 000 наличными пришли пятью тысячными, в конверты нужно 6 000 и 4 000.
        $state = F::state([F::env('main'), F::env('goal'), F::env('a'), F::env('b')]);
        $document = F::calc($state, DocumentType::Full, [F::bankIncome(30_000), F::cashIncome(5_000)], [
            F::row('main', plus: 20_000, transfer: 20_000, bank: 30_000),
            F::row('goal', plus: 5_000, transfer: 5_000),
            F::row('a', plus: 6_000),
            F::row('b', plus: 4_000),
        ])->document;

        $plan = NotesPlanner::plan($document, new NotesInput(Denomination::descending(), receiptNotes: [1 => Notes::of([1000 => 5])]));

        self::assertSame([], $plan->issues);
        self::assertTrue($plan->atmDeposit->isEmpty());
        self::assertEquals(F::rub(5_000), $plan->atmWithdrawAmount);
        self::assertSame([1000 => 5], $plan->row('a')?->putInExisting->counts);
        self::assertSame([1000 => 1], $plan->row('a')?->putInNew->counts);

        // Одной купюрой 5 000 те же деньги ложатся иначе, но снять всё равно нужно только 5 000.
        $single = NotesPlanner::plan($document, new NotesInput(Denomination::descending(), receiptNotes: [1 => Notes::of([5000 => 1])]));
        self::assertTrue($single->atmDeposit->isEmpty());
        self::assertEquals(F::rub(5_000), $single->atmWithdrawAmount);
    }

    public function testMissingOrWrongNotesFallBackToLargestFirst(): void
    {
        $document = self::reuseDocument(5_000, 8_000);

        $missing = NotesPlanner::plan($document, NotesInput::defaults());
        self::assertTrue($missing->has(NotesIssueCode::ReleasedNotesAssumed));
        self::assertSame([5000 => 2], $missing->row('a')?->takeOut->counts);

        $wrong = NotesPlanner::plan($document, new NotesInput(Denomination::descending(), ['a' => Notes::of([5000 => 1])]));
        self::assertTrue($wrong->has(NotesIssueCode::ReleasedNotesMismatch));
        self::assertSame([5000 => 2], $wrong->row('a')?->takeOut->counts);

        // Купюры названы для конверта, из которого ничего не вынимается.
        $extra = NotesPlanner::plan($document, new NotesInput(
            Denomination::descending(),
            ['a' => Notes::of([5000 => 2]), 'b' => Notes::of([500 => 1])],
        ));
        self::assertTrue($extra->has(NotesIssueCode::ReleasedNotesMismatch));
    }

    public function testAtmWithoutSuitableNotesIsReportedNotHidden(): void
    {
        // Нужно 3 000, банкомат выдаёт только 5 000: такую сумму он не выдаст вовсе.
        $state = F::state([F::env('main'), F::env('a')]);
        $document = F::calc($state, DocumentType::Full, [F::bankIncome(3_000)], [
            F::row('main', bank: 3_000),
            F::row('a', plus: 3_000),
        ])->document;

        $plan = NotesPlanner::plan($document, new NotesInput([Denomination::R5000]));

        self::assertTrue($plan->has(NotesIssueCode::ExchangeNeeded));
        self::assertTrue($plan->has(NotesIssueCode::AtmAmountUnavailable));
        self::assertNull($plan->exchange?->give);
        self::assertEquals(F::rub(3_000), $plan->atmWithdrawAmount);
    }

    public function testWithdrawalsAndLeftoverAppearInTheActionList(): void
    {
        $state = F::state([F::env('main', bank: 4_000), F::env('goal', bank: 500, bankExact: 300), F::env('a', cash: 20_000)]);
        $document = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: 15_500, transfer: 15_500, bank: 53_800),
            F::row('goal', plus: -500, transfer: -500),
            F::row('a', plus: 35_000, withdrawals: [F::toStorage(10_000)]),
        ])->document;

        $plan = ActionPlanner::plan($document, NotesInput::defaults());

        // Цель опустошена: по плану 500, на деле 300.
        $fromGoal = $plan->of(ActionKind::TransferFromGoal)[0];
        self::assertEquals(F::rub(500), $fromGoal->plan);
        self::assertEquals(F::rub(300), $fromGoal->actual);
        $toStorage = $plan->of(ActionKind::WithdrawalFromCash)[0];
        self::assertSame('Сейф', $toStorage->purpose);
        self::assertEquals(F::rub(10_000), $toStorage->plan);
        // На счёте по плану 4 000 + 15 500, на деле 3 800 + 15 500 − 200.
        $leave = $plan->of(ActionKind::LeaveOnMain)[0];
        self::assertEquals(F::rub(19_500), $leave->plan);
        self::assertEquals(F::rub(19_100), $leave->actual);
        self::assertEquals(F::rub(35_000), $plan->of(ActionKind::WithdrawCash)[0]->plan);
        self::assertSame([5000 => 7], $plan->of(ActionKind::PutIntoEnvelope)[0]->newNotes?->counts);
    }

    public function testChangeTableFindsTheFewestNotes(): void
    {
        $all = new ChangeTable(Denomination::descending());
        self::assertSame([5000 => 1, 2000 => 1, 1000 => 1, 500 => 1], $all->exact(17)?->counts);
        self::assertSame([], $all->exact(0)?->counts);

        // Только 5 000 и 2 000: 6 000 — это три по 2 000, а 1 000 и 3 000 не набрать.
        $coarse = new ChangeTable([Denomination::R5000, Denomination::R2000]);
        self::assertSame([2000 => 3], $coarse->exact(12)?->counts);
        self::assertNull($coarse->exact(2));
        self::assertNull($coarse->exact(6));
        self::assertSame(4, $coarse->reachableUpTo(6));
        self::assertSame(0, $coarse->reachableUpTo(3));

        // Число купюр минимально: сверка с перебором до 60 000 ₽ для каждого набора номиналов.
        foreach ([Denomination::descending(), self::WITHOUT_2000, [Denomination::R5000, Denomination::R2000]] as $allowed) {
            $table = new ChangeTable($allowed);
            $fewest = [0];
            for ($units = 1; $units <= 120; $units++) {
                $best = PHP_INT_MAX;
                foreach ($allowed as $denomination) {
                    $rest = $units - $denomination->units();
                    if ($rest >= 0 && $fewest[$rest] !== PHP_INT_MAX) {
                        $best = min($best, $fewest[$rest] + 1);
                    }
                }
                $fewest[] = $best;
                $notes = $table->exact($units);
                self::assertSame($best === PHP_INT_MAX, $notes === null);
                if ($notes !== null) {
                    self::assertSame($best, $notes->pieces());
                    self::assertSame($units, $notes->units());
                }
            }
        }
    }

    public function testNotesRejectUnknownDenominationsAndNegativeCounts(): void
    {
        self::assertEquals(F::rub(8_500), Notes::of([5000 => 1, 2000 => 1, 1000 => 1, 500 => 1])->total());
        self::assertSame(4, Notes::of([5000 => 1, 500 => 3, 1000 => 0])->pieces());

        foreach ([[100 => 1], [5000 => -1]] as $counts) {
            try {
                Notes::of($counts);
                self::fail('Ожидался отказ.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testPlacementIsOptimalAgainstExhaustiveSearch(): void
    {
        // Раскладка имеющихся купюр по конвертам сверяется с полным перебором на малых задачах.
        $random = new Randomizer(new Mt19937(4242));
        for ($i = 0; $i < 600; $i++) {
            // Купюр по 2 000 бывает больше остальных: именно их раскладка зависит от числа пятитысячных.
            $pool = [
                5000 => $random->getInt(0, 3),
                2000 => $random->getInt(0, 5),
                1000 => $random->getInt(0, 2),
                500 => $random->getInt(0, 2),
            ];
            $needs = [];
            for ($j = $random->getInt(1, 4); $j > 0; $j--) {
                $needs[] = $random->getInt(1, 20);
            }

            $state = [F::env('main', bank: 100_000), F::env('src', cash: 40_000)];
            $rows = [];
            $released = Notes::of($pool);
            $total = 0;
            foreach ($needs as $index => $units) {
                $state[] = F::env('n' . $index);
                $rows[] = F::row('n' . $index, plus: $units * 500);
                $total += $units * 500;
            }
            $take = intdiv($released->total()->kopecks, 100);
            $rows[] = F::row('src', plus: -$take);
            $rows[] = F::row('main', plus: $take - $total, transfer: $take - $total);
            $result = F::calc(F::state($state), DocumentType::Revision, [], $rows);
            self::assertTrue($result->isValid());

            $plan = NotesPlanner::plan($result->document, new NotesInput(Denomination::descending(), ['src' => $released]));

            $placed = $released->units() - $plan->atmDeposit->units();
            self::assertSame(self::bestPlacement(array_values($pool), $needs), $placed, 'Вносится больше необходимого.');
        }
    }

    /**
     * Полный перебор: наибольшая сумма (в шагах по 500 ₽), которую можно разложить по конвертам.
     *
     * @param list<int> $pool количество купюр по номиналам от крупных к мелким
     * @param list<int> $needs
     */
    private static function bestPlacement(array $pool, array $needs): int
    {
        $units = array_map(static fn (Denomination $d): int => $d->units(), Denomination::descending());
        $notes = [];
        foreach ($pool as $index => $count) {
            for ($k = 0; $k < $count; $k++) {
                $notes[] = $units[$index];
            }
        }
        $memo = [];
        $search = static function (int $at, array $left) use (&$search, &$memo, $notes): int {
            if ($at === count($notes)) {
                return 0;
            }
            // Конверты равноправны, поэтому состояние — номер купюры и остатки мест по возрастанию.
            sort($left);
            $key = $at . ':' . implode(',', $left);
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            $best = $search($at + 1, $left);
            foreach ($left as $bin => $capacity) {
                if ($capacity >= $notes[$at]) {
                    $left[$bin] -= $notes[$at];
                    $best = max($best, $notes[$at] + $search($at + 1, $left));
                    $left[$bin] += $notes[$at];
                }
            }

            return $memo[$key] = $best;
        };

        return $search(0, $needs);
    }

    public function testNotesPropertiesHoldForRandomDocuments(): void
    {
        $random = new Randomizer(new Mt19937(77));
        $checked = 0;
        $withDeposit = 0;
        for ($i = 0; $i < 3000; $i++) {
            $state = RandomSheets::state($random);
            $result = SheetCalculator::calculate($state, RandomSheets::input($random, $state), Day::of('2026-12-22'));
            if (!$result->isValid()) {
                continue;
            }
            $document = $result->document;
            $allowed = $random->getInt(0, 2) === 0 ? self::WITHOUT_2000 : Denomination::descending();
            $plan = ActionPlanner::plan($document, new NotesInput($allowed));
            $notes = $plan->notes;
            $checked++;

            $released = Notes::none();
            $placedExisting = Notes::none();
            $placedNew = Notes::none();
            foreach ($document->rows as $row) {
                $rowNotes = $notes->row($row->envelopeId);
                $change = $row->plus->minus($row->transfer);
                // Сумма купюр строки равна изменению её наличных.
                $byNotes = $rowNotes === null
                    ? Money::zero()
                    : $rowNotes->putIn()->total()->minus($rowNotes->takeOut->total());
                self::assertEquals($change, $byNotes);
                if ($rowNotes !== null) {
                    // Из конверта не вынимают и не кладут в него одновременно.
                    self::assertTrue($rowNotes->takeOut->isEmpty() || $rowNotes->putIn()->isEmpty());
                    $released = $released->plus($rowNotes->takeOut);
                    $placedExisting = $placedExisting->plus($rowNotes->putInExisting);
                    $placedNew = $placedNew->plus($rowNotes->putInNew);
                }
            }

            // Сумма новых купюр равна снятию; банкомат с купюрой 500 ₽ выдаёт любую сумму без размена.
            self::assertEquals($notes->atmWithdrawAmount, $placedNew->total());
            self::assertEquals($notes->atmWithdraw, $placedNew);
            self::assertNull($notes->exchange);
            // Имеющиеся купюры либо разложены, либо внесены: ни одна не потеряна.
            $cashReceipts = intdiv($document->totals->cashReceipts->kopecks, Denomination::UNIT_KOPECKS);
            self::assertSame(
                $released->units() + $cashReceipts,
                $placedExisting->units() + $notes->atmDeposit->units(),
            );
            // Снятие минус внесение равно рассчитанному по листу.
            self::assertTrue($plan->matchesSheet);
            self::assertEquals(
                $document->actions->atmNet,
                $notes->atmWithdrawAmount->minus($notes->atmDeposit->total()),
            );
            $withDeposit += $notes->atmDeposit->isEmpty() ? 0 : 1;
        }

        self::assertGreaterThan(600, $checked);
        self::assertGreaterThan(30, $withDeposit, 'Внесение встречается в выборке.');
    }
}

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
use BudgetPlan\Core\Notes\NotesPlan;
use BudgetPlan\Core\Notes\NotesPlanner;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\SheetCalculator;
use BudgetPlan\Core\Tests\Support\Fixture as F;
use BudgetPlan\Core\Tests\Support\RandomSheets;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Купюры и список действий (R08, F13, F14). Примеры C3, C4, C12. Все значения вымышлены. */
final class NotesTest extends TestCase
{
    private const array WITHOUT_2000 = [Denomination::R5000, Denomination::R1000, Denomination::R500];
    private const array WITHOUT_2000_AND_200 = [Denomination::R5000, Denomination::R1000, Denomination::R500, Denomination::R100];
    /** Банкомат, который не выдаёт купюр мельче 500 ₽. */
    private const array FROM_500 = [Denomination::R5000, Denomination::R2000, Denomination::R1000, Denomination::R500];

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
        $state = F::state([F::env('main', bank: 3_900), F::env('goal', bank: 100, bankExact: 60), F::env('a', cash: 20_000)]);
        $document = F::calc($state, DocumentType::Full, [F::bankIncome(50_000)], [
            F::row('main', plus: 15_100, transfer: 15_100, bank: 53_860),
            F::row('goal', plus: -100, transfer: -100),
            F::row('a', plus: 35_000, withdrawals: [F::toStorage(10_000)]),
        ])->document;

        $plan = ActionPlanner::plan($document, NotesInput::defaults());

        // Цель опустошена: по плану 100, на деле 60.
        $fromGoal = $plan->of(ActionKind::TransferFromGoal)[0];
        self::assertEquals(F::rub(100), $fromGoal->plan);
        self::assertEquals(F::rub(60), $fromGoal->actual);
        $toStorage = $plan->of(ActionKind::WithdrawalFromCash)[0];
        self::assertSame('Сейф', $toStorage->purpose);
        self::assertEquals(F::rub(10_000), $toStorage->plan);
        // На счёте по плану 3 900 + 15 100, на деле 3 860 + 15 100 − 40.
        $leave = $plan->of(ActionKind::LeaveOnMain)[0];
        self::assertEquals(F::rub(19_000), $leave->plan);
        self::assertEquals(F::rub(18_920), $leave->actual);
        self::assertEquals(F::rub(35_000), $plan->of(ActionKind::WithdrawCash)[0]->plan);
        self::assertSame([5000 => 7], $plan->of(ActionKind::PutIntoEnvelope)[0]->newNotes?->counts);
    }

    public function testChangeTableFindsTheFewestNotes(): void
    {
        // Суммы — в шагах по 100 ₽.
        $all = new ChangeTable(Denomination::descending());
        self::assertSame([5000 => 1, 2000 => 1, 1000 => 1, 500 => 1, 200 => 1, 100 => 1], $all->exact(88)?->counts);
        self::assertSame([200 => 2], $all->exact(4)?->counts);
        self::assertSame([200 => 1, 100 => 1], $all->exact(3)?->counts);
        self::assertSame([2000 => 2, 500 => 1, 200 => 1], $all->exact(47)?->counts);
        self::assertSame([], $all->exact(0)?->counts);

        // Только 5 000 и 2 000: 6 000 — это три по 2 000, а 1 000 и 3 000 не набрать.
        $coarse = new ChangeTable([Denomination::R5000, Denomination::R2000]);
        self::assertSame([2000 => 3], $coarse->exact(60)?->counts);
        self::assertNull($coarse->exact(10));
        self::assertNull($coarse->exact(30));
        self::assertSame(20, $coarse->reachableUpTo(30));
        self::assertSame(0, $coarse->reachableUpTo(15));

        // Банкомат без сотенных: 300 ₽ не набрать, 900 ₽ — это 500 и две по 200.
        $withoutHundreds = new ChangeTable([Denomination::R5000, Denomination::R1000, Denomination::R500, Denomination::R200]);
        self::assertNull($withoutHundreds->exact(3));
        self::assertSame([500 => 1, 200 => 2], $withoutHundreds->exact(9)?->counts);
        self::assertSame(2, $withoutHundreds->reachableUpTo(3));
        self::assertSame(0, $withoutHundreds->reachableUpTo(1));

        // Без разрешённых номиналов набирается только ноль.
        $nothing = new ChangeTable([]);
        self::assertSame([], $nothing->exact(0)?->counts);
        self::assertNull($nothing->exact(7));
        self::assertSame(0, $nothing->reachableUpTo(1_000_000));
    }

    /** @return iterable<string, array{list<Denomination>}> все 63 сочетания номиналов, которые может выдавать банкомат */
    public static function atmSets(): iterable
    {
        $all = Denomination::descending();
        for ($mask = 1; $mask < 2 ** count($all); $mask++) {
            $allowed = [];
            foreach ($all as $bit => $denomination) {
                if (($mask >> $bit) & 1) {
                    $allowed[] = $denomination;
                }
            }
            yield implode(', ', array_map(static fn (Denomination $d): string => (string) $d->value, $allowed)) => [$allowed];
        }
    }

    /** @param list<Denomination> $allowed */
    #[DataProvider('atmSets')]
    public function testChangeTableAgreesWithExhaustiveSearch(array $allowed): void
    {
        // Число купюр минимально, ближайшая набираемая сумма найдена верно: сверка с перебором до 150 000 ₽.
        // Выше 40 000 ₽ таблица не строится, остальное добирается самой крупной купюрой: перебор проверяет и это.
        $table = new ChangeTable($allowed);
        $fewest = [0];
        $reachable = 0;
        for ($units = 1; $units <= 1500; $units++) {
            $best = PHP_INT_MAX;
            foreach ($allowed as $denomination) {
                $rest = $units - $denomination->units();
                if ($rest >= 0 && $fewest[$rest] !== PHP_INT_MAX) {
                    $best = min($best, $fewest[$rest] + 1);
                }
            }
            $fewest[] = $best;
            $reachable = $best === PHP_INT_MAX ? $reachable : $units;

            // Каждая сумма спрашивается у новой таблицы: ответ не зависит от прежних вопросов.
            $fresh = $units % 7 === 0 ? new ChangeTable($allowed) : $table;
            self::assertSame($reachable, $fresh->reachableUpTo($units));
            $notes = $fresh->exact($units);
            self::assertSame($best === PHP_INT_MAX, $notes === null);
            if ($notes !== null) {
                self::assertSame($best, $notes->pieces());
                self::assertSame($units, $notes->units());
                self::assertSame([], array_diff(array_keys($notes->counts), array_map(static fn (Denomination $d): int => $d->value, $allowed)));
            }
        }
    }

    public function testChangeTableDoesNotGrowWithTheAmount(): void
    {
        // Наибольшая сумма, которую принимает ввод: 9 999 999 900 ₽. Память и время от неё не зависят.
        $before = memory_get_usage();
        $all = new ChangeTable(Denomination::descending());
        $notes = $all->exact(99_999_999);
        self::assertSame([5000 => 1_999_999, 2000 => 2, 500 => 1, 200 => 2], $notes?->counts);
        self::assertSame(99_999_999, $all->reachableUpTo(99_999_999));

        $coarse = new ChangeTable([Denomination::R5000, Denomination::R2000]);
        self::assertNull($coarse->exact(99_999_999));
        self::assertSame(99_999_990, $coarse->reachableUpTo(99_999_999));
        self::assertSame([5000 => 1_999_999, 2000 => 2], $coarse->exact(99_999_990)?->counts);
        self::assertLessThan(1_000_000, memory_get_usage() - $before);
    }

    public function testNotesRejectUnknownDenominationsAndNegativeCounts(): void
    {
        self::assertEquals(
            F::rub(8_800),
            Notes::of([5000 => 1, 2000 => 1, 1000 => 1, 500 => 1, 200 => 1, 100 => 1])->total(),
        );
        self::assertSame(88, Notes::of([5000 => 1, 2000 => 1, 1000 => 1, 500 => 1, 200 => 1, 100 => 1])->units());
        self::assertSame(4, Notes::of([5000 => 1, 500 => 3, 1000 => 0])->pieces());
        // От крупных к мелким, как бы их ни назвали.
        self::assertSame([500 => 1, 200 => 2, 100 => 3], Notes::of([100 => 3, 500 => 1, 200 => 2])->counts);

        foreach ([[50 => 1], [5000 => -1], [100 => -1]] as $counts) {
            try {
                Notes::of($counts);
                self::fail('Ожидался отказ.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testSmallNotesAreTakenFromTheAtmAndFromReleasedCash(): void
    {
        // В конверты нужно 2 300 и 400. Банкомат со всеми номиналами выдаёт их без размена.
        $state = F::state([F::env('main'), F::env('a'), F::env('b')]);
        $document = F::calc($state, DocumentType::Full, [F::bankIncome(2_700)], [
            F::row('main', bank: 2_700),
            F::row('a', plus: 2_300),
            F::row('b', plus: 400),
        ])->document;

        $plan = NotesPlanner::plan($document, NotesInput::defaults());
        self::assertSame([], $plan->issues);
        self::assertSame([2000 => 1, 200 => 1, 100 => 1], $plan->row('a')?->putInNew->counts);
        self::assertSame([200 => 2], $plan->row('b')?->putInNew->counts);
        self::assertSame([2000 => 1, 200 => 3, 100 => 1], $plan->atmWithdraw->counts);
        self::assertEquals(F::rub(2_700), $plan->atmWithdrawAmount);
        self::assertNull($plan->exchange);

        // Банкомат без купюр мельче 500 ₽: 2 000 он выдаст, а 700 — только пятисоткой с разменом и ещё 200 не выдаст вовсе.
        $coarse = NotesPlanner::plan($document, new NotesInput(self::FROM_500));
        self::assertTrue($coarse->has(NotesIssueCode::ExchangeNeeded));
        self::assertTrue($coarse->has(NotesIssueCode::AtmAmountUnavailable));
        self::assertEquals(F::rub(2_700), $coarse->atmWithdrawAmount);
        self::assertSame([2000 => 1], $coarse->atmWithdraw->counts);
        self::assertSame([200 => 3, 100 => 1], $coarse->exchange?->receive->counts);

        // Если добавить 300 в третий конверт, на размен уходит ровно 1 000 ₽.
        $state = F::state([F::env('main'), F::env('a'), F::env('b'), F::env('c')]);
        $document = F::calc($state, DocumentType::Full, [F::bankIncome(3_000)], [
            F::row('main', bank: 3_000),
            F::row('a', plus: 2_300),
            F::row('b', plus: 400),
            F::row('c', plus: 300),
        ])->document;
        $exchange = NotesPlanner::plan($document, new NotesInput(self::FROM_500));
        self::assertTrue($exchange->has(NotesIssueCode::ExchangeNeeded));
        self::assertFalse($exchange->has(NotesIssueCode::AtmAmountUnavailable));
        self::assertSame([2000 => 1, 1000 => 1], $exchange->atmWithdraw->counts);
        self::assertSame([1000 => 1], $exchange->exchange?->give?->counts);
        self::assertSame([200 => 4, 100 => 2], $exchange->exchange?->receive->counts);
        self::assertSame([2000 => 1, 200 => 1, 100 => 1], $exchange->row('a')?->putInNew->counts);

        // Высвобожденные мелкие купюры идут в дело раньше банкомата.
        $state = F::state([F::env('main'), F::env('src', cash: 900), F::env('a'), F::env('b')]);
        $document = F::calc($state, DocumentType::Revision, [], [
            F::row('main'),
            F::row('src', plus: -900),
            F::row('a', plus: 700),
            F::row('b', plus: 200),
        ])->document;
        $reuse = NotesPlanner::plan($document, new NotesInput(
            Denomination::descending(),
            ['src' => Notes::of([500 => 1, 200 => 1, 100 => 2])],
        ));
        self::assertSame([], $reuse->issues);
        self::assertSame([500 => 1, 200 => 1], $reuse->row('a')?->putInExisting->counts);
        self::assertSame([100 => 2], $reuse->row('b')?->putInExisting->counts);
        self::assertTrue($reuse->atmDeposit->isEmpty());
        self::assertTrue($reuse->atmWithdraw->isEmpty());

        // Купюры не названы: принят набор от крупных к мелким, 900 — это 500 и две по 200.
        $assumed = NotesPlanner::plan($document, NotesInput::defaults());
        self::assertTrue($assumed->has(NotesIssueCode::ReleasedNotesAssumed));
        self::assertSame([500 => 1, 200 => 2], $assumed->row('src')?->takeOut->counts);
    }

    public function testAmountsBelowOneHundredAreLeftToTheOwner(): void
    {
        // 50 ₽ купюрами не разложить: остаток оформлен изъятием, а лист честно говорит про мелочь.
        $state = F::state([F::env('a'), F::env('b')], main: null);
        $document = F::calc($state, DocumentType::Full, [F::cashIncome(5_350)], [
            F::row('a', plus: 5_350, withdrawals: [F::toTarget(50)]),
        ])->document;

        $plan = NotesPlanner::plan($document, NotesInput::defaults());

        self::assertTrue($plan->has(NotesIssueCode::SmallChange));
        self::assertSame([5000 => 1, 200 => 1, 100 => 1], $plan->row('a')?->putInExisting->counts);
    }

    /**
     * Случайная малая задача: из конверта src высвобождены купюры $pool, их раскладывают по конвертам с нуждами $needs.
     *
     * @param array<int, int> $pool номинал => количество, от крупных к мелким
     * @param list<int> $needs в шагах по 100 ₽
     */
    private static function placementPlan(array $pool, array $needs): NotesPlan
    {
        $state = [F::env('main', bank: 100_000), F::env('src', cash: 40_000)];
        $rows = [];
        $released = Notes::of($pool);
        $total = 0;
        foreach ($needs as $index => $units) {
            $state[] = F::env('n' . $index);
            $rows[] = F::row('n' . $index, plus: $units * 100);
            $total += $units * 100;
        }
        $take = intdiv($released->total()->kopecks, 100);
        $rows[] = F::row('src', plus: -$take);
        $rows[] = F::row('main', plus: $take - $total, transfer: $take - $total);
        $result = F::calc(F::state($state), DocumentType::Revision, [], $rows);
        self::assertTrue($result->isValid());

        return NotesPlanner::plan($result->document, new NotesInput(Denomination::descending(), ['src' => $released]));
    }

    public function testPlacementWithoutNotesOf200IsOptimalAgainstExhaustiveSearch(): void
    {
        // Раскладка имеющихся купюр по конвертам сверяется с полным перебором на малых задачах.
        // Без купюр по 200 ₽ она наилучшая: нужды — любые суммы, кратные 100 ₽.
        $random = new Randomizer(new Mt19937(4242));
        for ($i = 0; $i < 600; $i++) {
            // Купюр по 2 000 бывает больше остальных: именно их раскладка зависит от числа пятитысячных.
            $pool = [
                5000 => $random->getInt(0, 3),
                2000 => $random->getInt(0, 5),
                1000 => $random->getInt(0, 2),
                500 => $random->getInt(0, 2),
                200 => 0,
                100 => $random->getInt(0, 1) * $random->getInt(0, 4),
            ];
            $needs = [];
            for ($j = $random->getInt(1, 4); $j > 0; $j--) {
                // Каждая вторая задача — в суммах, кратных 500 ₽, как было до купюр 100 и 200 ₽.
                $needs[] = $i % 2 === 0 ? $random->getInt(1, 20) * 5 : $random->getInt(1, 100);
            }

            $plan = self::placementPlan($pool, $needs);

            $placed = Notes::of($pool)->units() - $plan->atmDeposit->units();
            self::assertSame(self::bestPlacement(array_values($pool), $needs), $placed, 'Вносится больше необходимого.');
        }
    }

    public function testPlacementWithNotesOf200IsWithinOneHundredPerOddEnvelope(): void
    {
        // С купюрами по 200 ₽ крупные купюры раскладываются первыми. Раскладка уступает наилучшей,
        // только когда после крупных купюр в конвертах остаётся нечётное число сотен, а сотенных на это
        // не хватило: не больше 100 ₽ на каждый такой конверт. Сверка с полным перебором.
        $random = new Randomizer(new Mt19937(2026));
        $exact = 0;
        $worse = 0;
        $largestGap = 0;
        $cases = 600;
        for ($i = 0; $i < $cases; $i++) {
            $pool = [
                5000 => $random->getInt(0, 2),
                2000 => $random->getInt(0, 3),
                1000 => $random->getInt(0, 2),
                500 => $random->getInt(0, 3),
                200 => $random->getInt(1, 5),
                100 => $random->getInt(0, 2),
            ];
            $needs = [];
            for ($j = $random->getInt(1, 4); $j > 0; $j--) {
                $needs[] = $random->getInt(1, 80);
            }

            $plan = self::placementPlan($pool, $needs);

            $placed = Notes::of($pool)->units() - $plan->atmDeposit->units();
            $gap = self::bestPlacement(array_values($pool), $needs) - $placed;
            // Конверты, в которых после крупных купюр осталось нечётное число сотен.
            $odd = 0;
            $smallPlaced = Notes::none();
            foreach ($needs as $index => $units) {
                $existing = $plan->row('n' . $index)?->putInExisting ?? Notes::none();
                $small = Notes::of([200 => $existing->count(Denomination::R200), 100 => $existing->count(Denomination::R100)]);
                $smallPlaced = $smallPlaced->plus($small);
                $odd += ($units - $existing->units() + $small->units()) % 2;
            }
            self::assertGreaterThanOrEqual(0, $gap);
            self::assertLessThanOrEqual(max(0, $odd - $pool[100]), $gap, 'Раскладка хуже обещанной границы.');
            self::assertLessThanOrEqual(count($needs), $gap);
            if ($gap > 0) {
                // Уступка возможна, только когда все сотенные разложены, а купюры по 200 ₽ остались.
                self::assertSame($pool[100], $smallPlaced->count(Denomination::R100));
                self::assertLessThan($pool[200], $smallPlaced->count(Denomination::R200));
            }
            $exact += $gap === 0 ? 1 : 0;
            $worse += $gap > 0 ? 1 : 0;
            $largestGap = max($largestGap, $gap);
        }

        // Граница не пустая: такие случаи в выборке есть, но их немного.
        self::assertGreaterThan(0, $worse);
        self::assertGreaterThan(intdiv($cases * 9, 10), $exact);
        self::assertLessThanOrEqual(2, $largestGap);
    }

    public function testLargeNotesGoFirstEvenWhenSmallOnesWouldFillOneHundredMore(): void
    {
        // Известная уступка, записанная явно. В конверты нужно 1 300 и 400, высвобождены 1 000, 500 и шесть по 200.
        // Наилучшая раскладка: 500 и четыре по 200 в первый, две по 200 во второй — 1 700, вносится только 1 000.
        // Крупные купюры идут первыми: 1 000 и 200 в первый, две по 200 во второй — 1 600.
        $plan = self::placementPlan([5000 => 0, 2000 => 0, 1000 => 1, 500 => 1, 200 => 6, 100 => 0], [13, 4]);

        self::assertSame([1000 => 1, 200 => 1], $plan->row('n0')?->putInExisting->counts);
        self::assertSame([200 => 2], $plan->row('n1')?->putInExisting->counts);
        self::assertSame([500 => 1, 200 => 3], $plan->atmDeposit->counts);
        // Недостающие 100 ₽ добираются в банкомате.
        self::assertSame([100 => 1], $plan->row('n0')?->putInNew->counts);
        self::assertEquals(F::rub(100), $plan->atmWithdrawAmount);
        self::assertSame(17, self::bestPlacement([0, 0, 1, 1, 6, 0], [13, 4]));
    }

    /**
     * Полный перебор: наибольшая сумма (в шагах по 100 ₽), которую можно разложить по конвертам.
     *
     * Каждая купюра по очереди пробуется в каждый конверт и мимо всех. Два сокращения перебора ответ
     * не меняют: поиск прекращается, когда разложено всё, что есть, или заполнено всё, что нужно;
     * сотенные кладутся в любой остаток без перебора, потому что 100 ₽ — шаг всех сумм.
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
        // Сколько стоят купюры начиная с данной.
        $rest = [count($notes) => 0];
        for ($at = count($notes) - 1; $at >= 0; $at--) {
            $rest[$at] = $rest[$at + 1] + $notes[$at];
        }
        $memo = [];
        $search = static function (int $at, array $left) use (&$search, &$memo, $notes, $rest): int {
            $bound = min($rest[$at], array_sum($left));
            if ($bound === 0 || $notes[$at] === 1) {
                return $bound;
            }
            // Конверты равноправны, поэтому состояние — номер купюры и остатки мест по возрастанию.
            sort($left);
            $key = $at . ':' . implode(',', $left);
            if (isset($memo[$key])) {
                return $memo[$key];
            }
            $best = $search($at + 1, $left);
            foreach ($left as $bin => $capacity) {
                if ($best === $bound) {
                    break;
                }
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

    public function testExhaustiveSearchItselfIsChecked(): void
    {
        // Перебор, с которым сверяется раскладка, проверен на задачах с очевидным ответом.
        self::assertSame(0, self::bestPlacement([1, 1, 0, 0, 0, 0], [15]));
        self::assertSame(60, self::bestPlacement([1, 3, 0, 0, 0, 0], [60]));
        self::assertSame(17, self::bestPlacement([0, 0, 1, 1, 6, 0], [13, 4]));
        self::assertSame(16, self::bestPlacement([0, 0, 1, 0, 6, 0], [13, 4]));
        self::assertSame(4, self::bestPlacement([0, 0, 0, 0, 3, 0], [3, 3]));
        self::assertSame(6, self::bestPlacement([0, 0, 0, 0, 3, 2], [3, 3]));
        self::assertSame(88, self::bestPlacement([1, 1, 1, 1, 1, 1], [88]));
        self::assertSame(87, self::bestPlacement([1, 1, 1, 1, 1, 1], [87]));
        self::assertSame(13, self::bestPlacement([0, 0, 0, 1, 4, 0], [14]));
        self::assertSame(9, self::bestPlacement([0, 0, 0, 0, 0, 9], [4, 3, 5]));
    }

    public function testNotesPropertiesHoldForRandomDocuments(): void
    {
        $random = new Randomizer(new Mt19937(77));
        $checked = 0;
        $withDeposit = 0;
        $withExchange = 0;
        $unavailable = 0;
        $smallNotes = 0;
        for ($i = 0; $i < 3000; $i++) {
            $state = RandomSheets::state($random);
            $result = SheetCalculator::calculate($state, RandomSheets::input($random, $state), Day::of('2026-12-22'));
            if (!$result->isValid()) {
                continue;
            }
            $document = $result->document;
            $variant = $random->getInt(0, 3);
            $allowed = [Denomination::descending(), Denomination::descending(), self::WITHOUT_2000_AND_200, self::FROM_500][$variant];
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

            // Сумма новых купюр равна снятию.
            self::assertEquals($notes->atmWithdrawAmount, $placedNew->total());
            if ($allowed !== self::FROM_500) {
                // Банкомат с купюрой 100 ₽ выдаёт любую сумму без размена.
                self::assertNull($notes->exchange);
            }
            if ($notes->exchange === null) {
                self::assertEquals($notes->atmWithdraw, $placedNew);
                self::assertFalse($notes->has(NotesIssueCode::ExchangeNeeded));
            } else {
                // Банкомат без мелких купюр: недостающее получают разменом, и лист об этом говорит.
                $withExchange++;
                self::assertTrue($notes->has(NotesIssueCode::ExchangeNeeded));
                self::assertFalse($notes->exchange->receive->isEmpty());
                if ($notes->exchange->give === null) {
                    self::assertTrue($notes->has(NotesIssueCode::AtmAmountUnavailable));
                } else {
                    $unavailable--;
                    self::assertFalse($notes->has(NotesIssueCode::AtmAmountUnavailable));
                    self::assertEquals($notes->exchange->give->total(), $notes->exchange->receive->total());
                    self::assertEquals($notes->atmWithdrawAmount, $notes->atmWithdraw->total());
                    // Снятое минус отданное на размен плюс полученное — это новые купюры в конвертах.
                    self::assertEquals(
                        $placedNew,
                        $notes->atmWithdraw->minus($notes->exchange->give)->plus($notes->exchange->receive),
                    );
                }
                $unavailable++;
            }
            // Банкомат выдаёт только разрешённые купюры.
            self::assertSame([], array_diff(
                array_keys($notes->atmWithdraw->counts),
                array_map(static fn (Denomination $d): int => $d->value, $allowed),
            ));
            $smallNotes += $placedNew->count(Denomination::R200) + $placedNew->count(Denomination::R100) > 0 ? 1 : 0;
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
        self::assertGreaterThan(30, $withExchange, 'Размен встречается в выборке.');
        self::assertGreaterThan(10, $withExchange - $unavailable, 'Размен на выдаваемую банкоматом сумму встречается в выборке.');
        self::assertGreaterThan(10, $unavailable, 'Сумма, которую банкомат не выдаст, встречается в выборке.');
        self::assertGreaterThan(300, $smallNotes, 'Купюры 100 и 200 ₽ встречаются в выборке.');
    }
}

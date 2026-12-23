<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Analytics\BalanceTimeline;
use BudgetPlan\Core\Analytics\DigestCalculator;
use BudgetPlan\Core\Analytics\PurposeTotal;
use BudgetPlan\Core\Analytics\SourceTotal;
use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeState;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Calendar\Period;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\DocumentInput;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\Receipt;
use BudgetPlan\Core\Sheet\ReceiptKind;
use BudgetPlan\Core\Sheet\Reconciliation;
use BudgetPlan\Core\Sheet\RowInput;
use BudgetPlan\Core\Sheet\SheetCalculator;
use BudgetPlan\Core\Sheet\Withdrawal;
use BudgetPlan\Core\Sheet\WithdrawalKind;
use BudgetPlan\Core\Tests\Support\Fixture as F;
use BudgetPlan\Core\Tests\Support\Ledger;
use BudgetPlan\Core\Tests\Support\RandomSheets;
use BudgetPlan\Core\Tree\NodeTotals;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Разрезы отчётов (R10): откуда пришло, куда изъято, остатки по типам и их ход
 * от документа к документу. Все значения вымышлены и посчитаны вручную.
 */
final class ReportsTest extends TestCase
{
    /**
     * Три документа одного бюджета.
     *
     * 01.04 начальные остатки: счёт 10 000, еда 4 000 наличными, накопления 30 000 в банке, резерв 5 000 наличными.
     * 10.04 раскладка 65 000: счёту 20 000, еде 25 000, накоплениям 15 000, резерву 5 000;
     *       в сейф 1 000 из еды и 3 000 из резерва.
     * 05.05 ревизия: на счёте 28 200,50, в еде 9 000; из сейфа вернулись 2 000 в еду, из еды 1 500 на поездку.
     */
    private static function ledger(): Ledger
    {
        $ledger = new Ledger(new BudgetState(
            [
                EnvelopeState::new('main', EnvelopeType::Current),
                EnvelopeState::new('food', EnvelopeType::Current),
                EnvelopeState::new('trip', EnvelopeType::Future),
                EnvelopeState::new('savings', EnvelopeType::Savings),
                EnvelopeState::new('reserve', EnvelopeType::Reserve),
            ],
            'main',
            null,
        ));
        $ledger->post(DocumentType::Initial, '2026-04-01', [], [
            F::row('main', bank: 10_000),
            F::row('food', cash: 4_000),
            F::row('savings', bank: 30_000),
            F::row('reserve', cash: 5_000),
        ]);
        $ledger->post(DocumentType::Full, '2026-04-10', [F::bankIncome(60_000), F::cashIncome(5_000)], [
            F::row('main', plus: 20_000, transfer: 20_000, bank: 70_000),
            F::row('food', plus: 25_000, withdrawals: [F::toStorage(1_000)]),
            F::row('trip'),
            F::row('savings', plus: 15_000, transfer: 15_000),
            F::row('reserve', plus: 5_000, withdrawals: [F::toStorage(3_000)]),
        ]);
        $ledger->post(DocumentType::Revision, '2026-05-05', [F::storageReturn(2_000)], [
            new RowInput(
                'main',
                Reconciliation::confirmed(),
                Reconciliation::entered(Money::ofKopecks(2_820_050)),
                Money::zero(),
                Money::zero(),
            ),
            F::row('food', plus: 2_000, cash: 9_000, withdrawals: [F::toTarget(1_500)]),
            F::row('trip'),
            F::row('savings'),
            F::row('reserve'),
        ]);

        return $ledger;
    }

    public function testReceiptsAreGroupedBySourceAndReturnsAreNotIncome(): void
    {
        $documents = self::ledger()->documents;

        $april = DigestCalculator::digest($documents, Period::month(2026, 4));
        self::assertEquals(
            [
                new SourceTotal(ReceiptKind::Income, 'Работа', F::rub(60_000)),
                new SourceTotal(ReceiptKind::Income, 'Подработка', F::rub(5_000)),
            ],
            $april->sources,
        );
        self::assertEquals(F::rub(65_000), $april->income);
        self::assertSame([1, 2], $april->documentNumbers);

        $may = DigestCalculator::digest($documents, Period::month(2026, 5));
        self::assertEquals([new SourceTotal(ReceiptKind::StorageReturn, 'Сейф', F::rub(2_000))], $may->sources);
        self::assertTrue($may->income->isZero());
        self::assertEquals(F::rub(2_000), $may->storageReturns);
        self::assertSame([3], $may->documentNumbers);

        $all = DigestCalculator::digest($documents, Period::allTime());
        self::assertCount(3, $all->sources);
        self::assertSame([1, 2, 3], $all->documentNumbers);
        // Сумма по источникам с видом «доход» равна доходу периода.
        $income = Money::zero();
        foreach ($all->sources as $source) {
            if ($source->kind === ReceiptKind::Income) {
                $income = $income->plus($source->amount);
            }
        }
        self::assertEquals($all->income, $income);
    }

    public function testSameSourceIsSummedAcrossDocuments(): void
    {
        $ledger = new Ledger(F::emptyState('a'));
        $ledger->post(DocumentType::Initial, '2026-01-05', [], [F::row('a', cash: 1_000)]);
        $ledger->post(DocumentType::Quick, '2026-01-10', [F::cashIncome(2_000)], [F::quickRow('a', plus: 2_000)]);
        $ledger->post(DocumentType::Quick, '2026-01-20', [F::cashIncome(3_500)], [F::quickRow('a', plus: 3_500)]);

        $digest = DigestCalculator::digest($ledger->documents, Period::month(2026, 1));

        self::assertEquals([new SourceTotal(ReceiptKind::Income, 'Подработка', F::rub(5_500))], $digest->sources);
    }

    public function testIncomeAndReturnWithTheSameNameStaySeparate(): void
    {
        $ledger = new Ledger(F::emptyState('a'));
        $ledger->post(DocumentType::Initial, '2026-01-05', [], [F::row('a', cash: 1_000)]);
        // Доход и возврат из хранения названы одинаково: в отчёте это разные строки.
        $ledger->post(DocumentType::Full, '2026-01-10', [
            new Receipt('Сейф', F::rub(2_000), Place::Cash, ReceiptKind::Income),
            new Receipt('Сейф', F::rub(1_500), Place::Cash, ReceiptKind::StorageReturn),
        ], [F::row('a', plus: 3_500)]);

        $digest = DigestCalculator::digest($ledger->documents, Period::allTime());

        self::assertEquals(
            [
                new SourceTotal(ReceiptKind::Income, 'Сейф', F::rub(2_000)),
                new SourceTotal(ReceiptKind::StorageReturn, 'Сейф', F::rub(1_500)),
            ],
            $digest->sources,
        );
        self::assertEquals(F::rub(2_000), $digest->income);
        self::assertEquals(F::rub(1_500), $digest->storageReturns);
    }

    public function testWithdrawalsAreGroupedByKindAndPurpose(): void
    {
        $documents = self::ledger()->documents;

        $april = DigestCalculator::digest($documents, Period::month(2026, 4));
        // Два изъятия в сейф из разных конвертов сложены: 1 000 + 3 000.
        self::assertEquals(
            [new PurposeTotal(WithdrawalKind::Storage, 'Сейф', F::rub(4_000), F::rub(4_000))],
            $april->purposes,
        );
        self::assertEquals(F::rub(4_000), $april->withdrawnToStorage);

        $all = DigestCalculator::digest($documents, Period::allTime());
        self::assertEquals(
            [
                new PurposeTotal(WithdrawalKind::Storage, 'Сейф', F::rub(4_000), F::rub(4_000)),
                new PurposeTotal(WithdrawalKind::TargetExpense, 'Поездка', F::rub(1_500), F::rub(1_500)),
            ],
            $all->purposes,
        );
        self::assertEquals(F::rub(1_500), $all->withdrawnToTarget);
    }

    public function testSamePurposeOfDifferentKindsStaysSeparate(): void
    {
        $ledger = new Ledger(F::emptyState('a'));
        $ledger->post(DocumentType::Initial, '2026-01-05', [], [F::row('a', cash: 9_000)]);
        $ledger->post(DocumentType::Revision, '2026-01-10', [], [F::row('a', withdrawals: [
            new Withdrawal(Place::Cash, F::rub(2_000), WithdrawalKind::Storage, 'Дача'),
            new Withdrawal(Place::Cash, F::rub(500), WithdrawalKind::TargetExpense, 'Дача'),
        ])]);

        $digest = DigestCalculator::digest($ledger->documents, Period::allTime());

        self::assertEquals(
            [
                new PurposeTotal(WithdrawalKind::Storage, 'Дача', F::rub(2_000), F::rub(2_000)),
                new PurposeTotal(WithdrawalKind::TargetExpense, 'Дача', F::rub(500), F::rub(500)),
            ],
            $digest->purposes,
        );
    }

    public function testConsumptionIsShownByPlanAndByExactBalances(): void
    {
        $documents = self::ledger()->documents;

        $may = DigestCalculator::digest($documents, Period::month(2026, 5));

        // По плану: счёт 30 000 − 28 000 (округлено), еда 28 000 − 9 000. Итого 21 000.
        self::assertEquals(F::rub(21_000), $may->consumption);
        // По точным: счёт 30 000 − 28 200,50, еда 19 000. Итого 20 799,50.
        self::assertEquals(Money::ofKopecks(2_079_950), $may->consumptionExact);
        self::assertTrue($may->unaccountedInflow->isZero());
        self::assertTrue($may->unaccountedInflowExact->isZero());
        // Возврат из сейфа и изъятие на поездку в потребление не попали.
        self::assertCount(1, $may->stretches);
        self::assertSame('2026-04-10', $may->stretches[0]->from->iso);
        self::assertSame('2026-05-05', $may->stretches[0]->to->iso);
    }

    public function testSavedOverThePeriods(): void
    {
        $documents = self::ledger()->documents;

        // Апрель: накопления +15 000, резерв 5 000 → 7 000, в сейф ушло 4 000.
        $april = DigestCalculator::digest($documents, Period::month(2026, 4));
        self::assertEquals(F::rub(17_000), $april->savedGrowth);
        self::assertEquals(F::rub(21_000), $april->saved);

        // Май: остатки накоплений не менялись, из сейфа забрали 2 000.
        $may = DigestCalculator::digest($documents, Period::month(2026, 5));
        self::assertTrue($may->savedGrowth->isZero());
        self::assertEquals(F::rub(-2_000), $may->saved);

        self::assertEquals(F::rub(19_000), DigestCalculator::digest($documents, Period::quarter(2026, 2))->saved);
    }

    public function testTimelineShowsBalancesByTypeAfterEachDocument(): void
    {
        $ledger = self::ledger();

        $points = BalanceTimeline::points($ledger->documents);

        self::assertCount(3, $points);
        self::assertSame([1, 2, 3], array_map(static fn ($point) => $point->number, $points));
        self::assertSame(['2026-04-01', '2026-04-10', '2026-05-05'], array_map(static fn ($point) => $point->date->iso, $points));
        self::assertSame(
            [DocumentType::Initial, DocumentType::Full, DocumentType::Revision],
            array_map(static fn ($point) => $point->type, $points),
        );

        $totals = static fn (int $cash, int $bank) => new NodeTotals(F::rub($cash), F::rub($cash), F::rub($bank), F::rub($bank));

        self::assertEquals(
            [
                'current' => $totals(4_000, 10_000),
                'future' => NodeTotals::zero(),
                'reserve' => $totals(5_000, 0),
                'savings' => $totals(0, 30_000),
            ],
            $points[0]->byType,
        );
        self::assertEquals(F::rub(49_000), $points[0]->total()->plan());
        self::assertEquals(F::rub(35_000), $points[0]->savedPlan());

        // После раскладки: 49 000 + 65 000 − 4 000 в сейф.
        self::assertEquals($totals(28_000, 30_000), $points[1]->byType['current']);
        self::assertEquals($totals(7_000, 0), $points[1]->byType['reserve']);
        self::assertEquals($totals(0, 45_000), $points[1]->byType['savings']);
        self::assertEquals(F::rub(110_000), $points[1]->total()->plan());
        self::assertEquals(F::rub(52_000), $points[1]->savedPlan());

        // После ревизии на счёте по плану 28 000, фактически 28 200,50.
        self::assertEquals(
            new NodeTotals(F::rub(9_500), F::rub(9_500), F::rub(28_000), Money::ofKopecks(2_820_050)),
            $points[2]->byType['current'],
        );
        self::assertEquals(F::rub(89_500), $points[2]->total()->plan());
        self::assertEquals(Money::ofKopecks(8_970_050), $points[2]->total()->exact());
        self::assertEquals(F::rub(52_000), $points[2]->savedPlan());

        // Последняя точка — это текущие остатки бюджета.
        self::assertEquals(BalanceTimeline::byType($ledger->state), $points[2]->byType);
    }

    public function testEnvelopeOutsideADocumentKeepsItsPlaceInTheTimeline(): void
    {
        $ledger = new Ledger(F::emptyState('a', 'savings'));
        $ledger->post(DocumentType::Initial, '2026-01-05', [], [F::row('a', cash: 1_000), F::row('savings', cash: 8_000)]);
        // Быстрая раскладка касается только одного конверта.
        $ledger->post(DocumentType::Quick, '2026-01-10', [F::cashIncome(2_000)], [F::quickRow('a', plus: 2_000)]);

        $points = BalanceTimeline::points($ledger->documents);

        self::assertEquals(F::rub(8_000), $points[1]->savedPlan());
        self::assertEquals(F::rub(11_000), $points[1]->total()->plan());
        self::assertSame([], BalanceTimeline::points([]));
    }

    public function testPeriodStartsWhereThePreviousOneEnded(): void
    {
        $documents = self::ledger()->documents;
        $points = BalanceTimeline::points($documents);

        // Март: документов ещё нет.
        self::assertNull(BalanceTimeline::opening($points, Period::month(2026, 3)));
        self::assertNull(BalanceTimeline::closing($points, Period::month(2026, 3)));
        // Апрель начинается с нуля и заканчивается листом от 10.04.
        self::assertNull(BalanceTimeline::opening($points, Period::month(2026, 4)));
        self::assertSame(2, BalanceTimeline::closing($points, Period::month(2026, 4))?->number);
        // Май начинается с того, чем кончился апрель.
        self::assertSame(2, BalanceTimeline::opening($points, Period::month(2026, 5))?->number);
        self::assertSame(3, BalanceTimeline::closing($points, Period::month(2026, 5))?->number);
        // Июнь без документов: начало и конец совпадают.
        self::assertSame(3, BalanceTimeline::opening($points, Period::month(2026, 6))?->number);
        self::assertSame(3, BalanceTimeline::closing($points, Period::month(2026, 6))?->number);
        // Квартал: лист от 01.04 датирован его первым днём и относится к нему, а не к предыдущему.
        self::assertNull(BalanceTimeline::opening($points, Period::quarter(2026, 2)));
        self::assertNull(BalanceTimeline::closing($points, Period::quarter(2026, 1)));
        self::assertSame(3, BalanceTimeline::closing($points, Period::allTime())?->number);
        self::assertNull(BalanceTimeline::opening($points, Period::allTime()));
    }

    public function testBalanceOfThePeriodAddsUp(): void
    {
        $documents = self::ledger()->documents;
        $points = BalanceTimeline::points($documents);

        // Апрель: 0 + начальные 49 000 + пришло 65 000 − в сейф 4 000 = 110 000.
        $april = DigestCalculator::digest($documents, Period::month(2026, 4));
        self::assertEquals(F::rub(49_000), $april->initialBalance);
        self::assertEquals(F::rub(110_000), $april->balanceChange());
        // Май: 110 000 + из сейфа 2 000 − поездка 1 500 − потрачено 21 000 = 89 500.
        $may = DigestCalculator::digest($documents, Period::month(2026, 5));
        self::assertTrue($may->initialBalance->isZero());
        self::assertEquals(F::rub(-20_500), $may->balanceChange());
        self::assertEquals(
            F::rub(89_500),
            BalanceTimeline::opening($points, Period::month(2026, 5))?->total()->plan()->plus($may->balanceChange()),
        );
    }

    public function testTimelineEndsAtTheLedgerBalancesOnRandomChains(): void
    {
        $random = new Randomizer(new Mt19937(20261223));
        $today = Day::of('2027-12-31');
        $dates = ['2026-11-20', '2026-12-10', '2026-12-30', '2027-01-19', '2027-02-08', '2027-02-28'];
        $periods = [
            Period::month(2026, 11), Period::month(2026, 12), Period::month(2027, 1), Period::month(2027, 2),
            Period::quarter(2026, 4), Period::quarter(2027, 1), Period::year(2026), Period::year(2027), Period::allTime(),
        ];
        $documents = 0;
        $spending = 0;

        for ($chain = 0; $chain < 300; $chain++) {
            // Случайные остатки вводятся начальной ревизией в пустой бюджет с теми же конвертами.
            $target = RandomSheets::state($random);
            $state = new BudgetState(
                array_map(static fn (EnvelopeState $e) => EnvelopeState::new($e->id, $e->type), array_values($target->envelopes)),
                'main',
                null,
            );
            $initial = new DocumentInput(DocumentType::Initial, Day::of(F::PREVIOUS), [], array_map(
                static fn (EnvelopeState $e) => new RowInput(
                    $e->id,
                    Reconciliation::entered($e->cash->exact),
                    Reconciliation::entered($e->bank->exact),
                    Money::zero(),
                    Money::zero(),
                ),
                array_values($target->envelopes),
            ));
            $chainDocuments = [];
            $inputs = [$initial];
            for ($step = 0; $step < 6; $step++) {
                $input = $inputs[$step] ?? RandomSheets::input($random, $state);
                $input = new DocumentInput($input->type, Day::of($dates[$step]), $input->receipts, $input->rows);
                $result = SheetCalculator::calculate($state, $input, $today);
                if (!$result->isValid()) {
                    self::assertGreaterThan(0, $step, 'Начальная ревизия обязана пройти.');
                    continue;
                }
                self::assertNotNull($result->stateAfter);
                $state = $result->stateAfter;
                $chainDocuments[] = $result->document;
                $documents++;

                $points = BalanceTimeline::points($chainDocuments);
                self::assertEquals(BalanceTimeline::byType($state), $points[count($points) - 1]->byType);
            }

            // Баланс каждого периода сходится: начало + изменение за период = конец.
            $points = BalanceTimeline::points($chainDocuments);
            foreach ($periods as $period) {
                $digest = DigestCalculator::digest($chainDocuments, $period);
                $opening = BalanceTimeline::opening($points, $period)?->total()->plan() ?? Money::zero();
                $closing = BalanceTimeline::closing($points, $period)?->total()->plan() ?? Money::zero();
                self::assertEquals($closing, $opening->plus($digest->balanceChange()));
                $spending += $digest->consumption->isZero() ? 0 : 1;
            }
        }
        self::assertGreaterThan(300, $spending, 'В выборке есть периоды с расходом.');

        // Цепочки не выродились в одни начальные ревизии.
        self::assertGreaterThan(600, $documents);
    }
}

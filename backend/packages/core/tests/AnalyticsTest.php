<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Analytics\ConsumptionEstimator;
use BudgetPlan\Core\Analytics\DigestCalculator;
use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeState;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Calendar\Period;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Tests\Support\Fixture as F;
use BudgetPlan\Core\Tests\Support\Ledger;
use PHPUnit\Framework\TestCase;

/**
 * Оценка потребления и дайджесты (R10) на цепочках документов.
 * Примеры C5, C6, C13, C15, C16. Все значения вымышлены.
 */
final class AnalyticsTest extends TestCase
{
    /** C5 и C15: полная раскладка 20.01 с итогом 30 000, быстрая 05.02 на 15 000, ревизия 10.02 с остатком 3 500. */
    private static function quickTopUpLedger(): Ledger
    {
        $ledger = new Ledger(F::emptyState('food', 'other'));
        $ledger->post(DocumentType::Initial, '2026-01-05', [], [F::row('food', cash: 2_000), F::row('other', cash: 7_000)]);
        $ledger->post(DocumentType::Full, '2026-01-20', [F::cashIncome(28_000)], [F::row('food', plus: 28_000), F::row('other')]);
        $ledger->post(DocumentType::Quick, '2026-02-05', [F::cashIncome(15_000)], [F::quickRow('food', plus: 15_000)]);
        $ledger->post(DocumentType::Revision, '2026-02-10', [], [F::row('food', cash: 3_500), F::row('other')]);

        return $ledger;
    }

    public function testC5QuickTopUpBetweenReconciliations(): void
    {
        $ledger = self::quickTopUpLedger();

        // После полной раскладки в конверте было 30 000.
        self::assertEquals(F::rub(30_000), $ledger->documents[1]->row('food')?->cash->endPlan);
        // Быстрая раскладка не сверяет: остальные конверты в документ не входят.
        self::assertNull($ledger->documents[2]->row('other'));
        self::assertSame(0, $ledger->documents[2]->totals->reconciledPlaces);

        $stretches = ConsumptionEstimator::stretches($ledger->documents);
        self::assertCount(2, $stretches);
        // 30 000 + 15 000 − 3 500 = 41 500.
        self::assertSame('2026-01-20', $stretches[1]->from->iso);
        self::assertSame('2026-02-10', $stretches[1]->to->iso);
        self::assertEquals(F::rub(41_500), $stretches[1]->consumption);
        self::assertTrue($stretches[1]->unaccountedInflow->isZero());
        self::assertTrue($stretches[1]->isComplete());
    }

    public function testC15StretchBelongsToTheMonthWhereItEnded(): void
    {
        $ledger = self::quickTopUpLedger();

        $february = DigestCalculator::digest($ledger->documents, Period::month(2026, 2));
        self::assertEquals(F::rub(15_000), $february->income);
        self::assertEquals(F::rub(15_000), $february->allocated);
        self::assertEquals(F::rub(15_000), $february->allocatedByEnvelope['food']);
        // В феврале строка «20 января – 10 февраля: 41 500».
        self::assertCount(1, $february->stretches);
        self::assertSame('2026-01-20', $february->stretches[0]->from->iso);
        self::assertSame('2026-02-10', $february->stretches[0]->to->iso);
        self::assertEquals(F::rub(41_500), $february->consumption);

        // В январском отчёте этого отрезка нет: там только 05.01–20.01 без расхода.
        $january = DigestCalculator::digest($ledger->documents, Period::month(2026, 1));
        self::assertEquals(F::rub(28_000), $january->income);
        self::assertCount(1, $january->stretches);
        self::assertSame('2026-01-20', $january->stretches[0]->to->iso);
        self::assertTrue($january->consumption->isZero());

        // Квартал, год и всё время сходятся между собой и с суммой месяцев.
        foreach ([Period::quarter(2026, 1), Period::year(2026), Period::allTime()] as $period) {
            $digest = DigestCalculator::digest($ledger->documents, $period);
            self::assertEquals(F::rub(43_000), $digest->income);
            self::assertEquals(F::rub(41_500), $digest->consumption);
            self::assertCount(2, $digest->stretches);
        }
        self::assertFalse(DigestCalculator::digest($ledger->documents, Period::month(2026, 3))->hasConsumptionData());
    }

    public function testInitialBalancesAreNeitherIncomeNorInflow(): void
    {
        $ledger = self::quickTopUpLedger();

        $january = DigestCalculator::digest($ledger->documents, Period::month(2026, 1));

        // Начальные 9 000 не попали ни в доход, ни в неучтённый приход.
        self::assertEquals(F::rub(28_000), $january->income);
        self::assertTrue($january->unaccountedInflow->isZero());
    }

    public function testNoConsumptionDataBeforeTheFirstPairOfReconciliations(): void
    {
        $ledger = new Ledger(F::emptyState('food'));
        self::assertFalse(DigestCalculator::digest($ledger->documents, Period::allTime())->hasConsumptionData());

        $ledger->post(DocumentType::Initial, '2026-01-05', [], [F::row('food', cash: 2_000)]);
        $ledger->post(DocumentType::Quick, '2026-01-10', [F::cashIncome(5_000)], [F::quickRow('food', plus: 5_000)]);

        $digest = DigestCalculator::digest($ledger->documents, Period::allTime());
        self::assertFalse($digest->hasConsumptionData());
        self::assertEquals(F::rub(5_000), $digest->income);
    }

    /**
     * C6: в начале 20 000, поступило 70 000, выведено в сейф 10 000, осталось 25 000.
     *
     * @param bool $withInternalTransfer добавить внутренний перевод 5 000 между конвертами
     * @param bool $withStorageReturn C16: возврат 4 000 из сейфа, остаток на сверке 29 000
     */
    private static function storageLedger(bool $withInternalTransfer, bool $withStorageReturn): Ledger
    {
        $state = new BudgetState(
            [
                EnvelopeState::new('main', EnvelopeType::Current),
                EnvelopeState::new('a', EnvelopeType::Current),
                EnvelopeState::new('b', EnvelopeType::Future),
            ],
            'main',
            null,
        );
        $ledger = new Ledger($state);
        $ledger->post(DocumentType::Initial, '2026-03-01', [], [F::row('a', cash: 20_000)]);
        $ledger->post(DocumentType::Full, '2026-03-10', [F::bankIncome(70_000)], [
            F::row('main', bank: 70_000),
            F::row('a', plus: 70_000, withdrawals: [F::toStorage(10_000)]),
            F::row('b'),
        ]);
        if ($withInternalTransfer) {
            $ledger->post(DocumentType::Revision, '2026-03-12', [], [
                F::row('main'),
                F::row('a', plus: -5_000),
                F::row('b', plus: 5_000),
            ]);
        }
        if ($withStorageReturn) {
            $ledger->post(DocumentType::Revision, '2026-03-15', [F::storageReturn(4_000)], [
                F::row('main'),
                F::row('a', plus: 4_000),
                F::row('b'),
            ]);
        }
        $left = $withStorageReturn ? 29_000 : 25_000;
        $inB = $withInternalTransfer ? 5_000 : 0;
        $ledger->post(DocumentType::Revision, '2026-03-25', [], [
            F::row('main', bank: 0),
            F::row('a', cash: $left - $inB),
            F::row('b', cash: $inB),
        ]);

        return $ledger;
    }

    public function testC6WithdrawalToStorageIsNotConsumption(): void
    {
        $ledger = self::storageLedger(false, false);

        $march = DigestCalculator::digest($ledger->documents, Period::month(2026, 3));

        // 20 000 + 70 000 − 10 000 − 25 000 = 55 000.
        self::assertEquals(F::rub(70_000), $march->income);
        self::assertEquals(F::rub(55_000), $march->consumption);
        self::assertEquals(F::rub(10_000), $march->withdrawnToStorage);
        self::assertTrue($march->withdrawnToTarget->isZero());
        // Изъятие видно в документе с назначением.
        $withdrawal = $ledger->documents[1]->row('a')?->withdrawals[0];
        self::assertSame('Сейф', $withdrawal?->purpose);
        self::assertSame(Place::Cash, $withdrawal?->place);
        // Банкомат: нужно 70 000 наличными, включая те, что уйдут в сейф.
        self::assertEquals(F::rub(70_000), $ledger->documents[1]->actions->withdrawFromAtm());
    }

    public function testC6InternalTransferDoesNotChangeTheResult(): void
    {
        $plain = DigestCalculator::digest(self::storageLedger(false, false)->documents, Period::month(2026, 3));
        $moved = DigestCalculator::digest(self::storageLedger(true, false)->documents, Period::month(2026, 3));

        self::assertEquals($plain->consumption, $moved->consumption);
        self::assertEquals($plain->income, $moved->income);
        self::assertEquals($plain->allocated, $moved->allocated);
        self::assertEquals(F::rub(55_000), $moved->consumption);
        // Перевод виден только в распределении по конвертам.
        self::assertEquals(F::rub(5_000), $moved->allocatedByEnvelope['b']);
        self::assertEquals(F::rub(65_000), $moved->allocatedByEnvelope['a']);
    }

    public function testC16ReturnFromStorageIsNotIncome(): void
    {
        $ledger = self::storageLedger(false, true);

        $march = DigestCalculator::digest($ledger->documents, Period::month(2026, 3));

        self::assertEquals(F::rub(70_000), $march->income);
        self::assertEquals(F::rub(4_000), $march->storageReturns);
        self::assertEquals(F::rub(55_000), $march->consumption);
        // Отложено: прирост накоплений и резерва 0 + в сейф 10 000 − возврат 4 000.
        self::assertTrue($march->savedGrowth->isZero());
        self::assertEquals(F::rub(6_000), $march->saved);
        // Возврат распределён, как любое поступление.
        self::assertEquals(F::rub(74_000), $march->allocated);
    }

    public function testC13UnaccountedInflow(): void
    {
        $ledger = new Ledger(F::emptyState('main', 'savings'));
        $ledger->post(DocumentType::Initial, '2026-04-01', [], [F::row('savings', bank: 100_000)]);
        // Цель по учёту 100 000, факт 100 500.
        $revision = $ledger->post(DocumentType::Revision, '2026-04-20', [], [
            F::row('main'),
            F::row('savings', bank: 100_500),
        ]);

        self::assertEquals(F::rub(500), $revision->totals->unaccountedInflow());
        self::assertTrue($revision->totals->consumption()->isZero());

        $april = DigestCalculator::digest($ledger->documents, Period::month(2026, 4));
        self::assertTrue($april->income->isZero());
        self::assertTrue($april->consumption->isZero());
        self::assertEquals(F::rub(500), $april->unaccountedInflow);
        // Проценты увеличили накопления: это прирост, хотя и не из дохода.
        self::assertEquals(F::rub(500), $april->saved);
    }

    public function testMoneyMovedBetweenEnvelopesWithoutRecordIsNotConsumption(): void
    {
        // F05: невыполненный перевод оставил 5 000 на основном счёте вместо цели. Сальдо бюджета ноль.
        $ledger = new Ledger(F::emptyState('main', 'goal'));
        $ledger->post(DocumentType::Initial, '2026-05-01', [], [F::row('main', bank: 10_000), F::row('goal', bank: 20_000)]);
        $revision = $ledger->post(DocumentType::Revision, '2026-05-15', [], [
            F::row('main', bank: 15_000),
            F::row('goal', bank: 15_000),
        ]);

        self::assertTrue($revision->totals->consumption()->isZero());
        self::assertTrue($revision->totals->unaccountedInflow()->isZero());
        // По строкам разница видна.
        self::assertEquals(F::rub(5_000), $revision->row('main')?->bank->differencePlan());
        self::assertEquals(F::rub(-5_000), $revision->row('goal')?->bank->differencePlan());
    }

    public function testSavedCountsGrowthOfSavingsAndReserve(): void
    {
        $ledger = new Ledger(F::emptyState('main', 'savings', 'reserve', 'food'));
        $ledger->post(DocumentType::Initial, '2026-06-01', [], [
            F::row('savings', bank: 50_000),
            F::row('reserve', cash: 10_000),
        ]);
        $ledger->post(DocumentType::Full, '2026-06-10', [F::bankIncome(40_000)], [
            F::row('main', plus: 10_000, transfer: 10_000, bank: 40_000),
            F::row('savings', plus: 12_000, transfer: 12_000),
            F::row('reserve', plus: -2_000),
            F::row('food', plus: 20_000),
        ]);

        $june = DigestCalculator::digest($ledger->documents, Period::month(2026, 6));

        // Накопления +12 000, резерв −2 000. Начальные 60 000 приростом не считаются.
        self::assertEquals(F::rub(10_000), $june->savedGrowth);
        self::assertEquals(F::rub(10_000), $june->saved);
        self::assertEquals(F::rub(40_000), $june->income);
        self::assertEquals(F::rub(18_000), $ledger->documents[1]->actions->withdrawFromAtm());
    }

    public function testStretchWithUnreconciledRowsIsMarkedIncomplete(): void
    {
        $ledger = new Ledger(F::emptyState('a', 'b'));
        $ledger->post(DocumentType::Initial, '2026-07-01', [], [F::row('a', cash: 5_000), F::row('b', cash: 5_000)]);
        // Строка b не сверена: её расход попадёт в следующий отрезок.
        $ledger->post(DocumentType::Revision, '2026-07-10', [], [F::row('a', cash: 3_000)]);
        $ledger->post(DocumentType::Revision, '2026-07-20', [], [F::row('a', cash: 2_000), F::row('b', cash: 1_000)]);

        $stretches = ConsumptionEstimator::stretches($ledger->documents);

        self::assertFalse($stretches[0]->isComplete());
        self::assertSame(2, $stretches[0]->skippedPlaces);
        self::assertEquals(F::rub(2_000), $stretches[0]->consumption);
        self::assertTrue($stretches[1]->isComplete());
        self::assertEquals(F::rub(5_000), $stretches[1]->consumption);
        // В сумме за месяц расход полный: 10 000 − 3 000.
        self::assertEquals(F::rub(7_000), DigestCalculator::digest($ledger->documents, Period::month(2026, 7))->consumption);
    }

    public function testPeriodBoundaries(): void
    {
        $ledger = new Ledger(F::emptyState('a'));
        $ledger->post(DocumentType::Initial, '2025-12-31', [], [F::row('a', cash: 1_000)]);
        $ledger->post(DocumentType::Quick, '2026-01-01', [F::cashIncome(2_000)], [F::quickRow('a', plus: 2_000)]);
        $ledger->post(DocumentType::Quick, '2026-03-31', [F::cashIncome(3_000)], [F::quickRow('a', plus: 3_000)]);
        $ledger->post(DocumentType::Quick, '2026-04-01', [F::cashIncome(4_000)], [F::quickRow('a', plus: 4_000)]);

        $income = static fn (Period $period) => DigestCalculator::digest($ledger->documents, $period)->income;

        self::assertEquals(F::rub(2_000), $income(Period::month(2026, 1)));
        self::assertEquals(F::rub(5_000), $income(Period::quarter(2026, 1)));
        self::assertEquals(F::rub(4_000), $income(Period::quarter(2026, 2)));
        self::assertEquals(F::rub(9_000), $income(Period::year(2026)));
        self::assertTrue($income(Period::year(2025))->isZero());
        self::assertEquals(F::rub(9_000), $income(Period::allTime()));
        // Февраль високосного и обычного года.
        self::assertSame('2028-02-29', Period::month(2028, 2)->to?->iso);
        self::assertSame('2026-02-28', Period::month(2026, 2)->to?->iso);
    }
}

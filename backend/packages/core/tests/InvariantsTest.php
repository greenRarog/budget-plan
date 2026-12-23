<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Money\Rounding;
use BudgetPlan\Core\Sheet\CalculationResult;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\SheetCalculator;
use BudgetPlan\Core\Tests\Support\RandomSheets;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Свойства, которые обязаны выполняться для любого зафиксированного документа.
 * Документы случайные, но воспроизводимые: генератор запускается с постоянным зерном.
 */
final class InvariantsTest extends TestCase
{
    private const int DOCUMENTS = 4000;
    private const int STEP = Rounding::STEP_KOPECKS;

    public function testInvariantsHoldForRandomDocuments(): void
    {
        $random = new Randomizer(new Mt19937(20261222));
        $valid = 0;
        $emptied = 0;
        $byType = [];

        for ($i = 0; $i < self::DOCUMENTS; $i++) {
            $state = RandomSheets::state($random);
            $input = RandomSheets::input($random, $state);
            $today = Day::of('2026-12-22');

            $result = SheetCalculator::calculate($state, $input, $today);
            self::assertEquals($result, SheetCalculator::calculate($state, $input, $today), 'Расчёт воспроизводим.');

            if (!$result->isValid()) {
                self::assertNull($result->stateAfter, 'Документ с нарушениями не даёт нового состояния.');
                continue;
            }
            $valid++;
            $byType[$input->type->value] = ($byType[$input->type->value] ?? 0) + 1;
            $emptied += self::assertInvariants($state, $result);
        }

        // Проверка не должна выродиться в перебор одних отказов.
        self::assertGreaterThan(self::DOCUMENTS / 5, $valid);
        self::assertGreaterThan(50, $emptied, 'Опустошение мест встречается в выборке.');
        foreach ([DocumentType::Full, DocumentType::Quick, DocumentType::Revision] as $type) {
            self::assertGreaterThan(100, $byType[$type->value] ?? 0, 'Мало документов вида ' . $type->value);
        }
    }

    /** @return int сколько мест опустошено */
    private static function assertInvariants(BudgetState $before, CalculationResult $result): int
    {
        $document = $result->document;
        $totals = $document->totals;
        $after = $result->stateAfter;
        self::assertNotNull($after);

        $startPlan = $endPlan = $startExact = $endExact = Money::zero();
        $bankChange = $bankWithdrawn = Money::zero();
        $emptied = 0;

        foreach ($document->rows as $row) {
            foreach ([Place::Cash, Place::Bank] as $placeKind) {
                $place = $row->place($placeKind);
                $startPlan = $startPlan->plus($place->startPlan);
                $endPlan = $endPlan->plus($place->endPlan);
                $startExact = $startExact->plus($place->startExact);
                $endExact = $endExact->plus($place->endExact);

                // Ни по плану, ни на деле место не уходит в минус: долгов нет.
                self::assertFalse($place->endPlan->isNegative());
                self::assertFalse($place->endExact->isNegative());
                self::assertFalse($place->withdrawnActual->isNegative());
                self::assertEquals($place->startPlan->plus($place->change), $place->endPlan);
                if ($place->emptied) {
                    $emptied++;
                    self::assertTrue($place->endPlan->isZero());
                    self::assertTrue($place->endExact->isZero());
                }
                // Состояние после документа повторяет итог строки.
                $stored = $after->envelope($row->envelopeId)?->balance($placeKind);
                self::assertEquals($place->endPlan, $stored?->plan);
                self::assertEquals($place->endExact, $stored?->exact);
            }
            self::assertTrue($row->cash->endPlan->isMultipleOf(self::STEP), 'Итог наличными кратен 500 ₽.');
            // Строка листа: сумма = остаток + плюс; итог наличными = сумма − перенос − изъятие.
            self::assertEquals(
                $row->sum()->minus($row->transfer)->minus($row->cash->withdrawnPlan),
                $row->cash->endPlan,
            );
            self::assertEquals(
                $row->bank->startPlan->plus($row->transfer)->minus($row->bank->withdrawnPlan),
                $row->bank->endPlan,
            );
            $bankChange = $bankChange->plus($row->bank->change);
            $bankWithdrawn = $bankWithdrawn->plus($row->bank->withdrawnPlan);
        }

        // Конверты вне документа не изменились.
        foreach ($before->envelopes as $envelope) {
            if ($document->row($envelope->id) === null) {
                self::assertEquals($envelope, $after->envelope($envelope->id));
            }
        }

        $withdrawnPlan = $totals->withdrawnStoragePlan->plus($totals->withdrawnTargetPlan);
        $withdrawnActual = $totals->withdrawnStorageActual->plus($totals->withdrawnTargetActual);

        // Всё пришедшее распределено.
        self::assertTrue($totals->remaining()->isZero());
        // Деньги не появляются и не исчезают: итог = начало + поступления − изъятия.
        self::assertEquals($startPlan->plus($totals->receipts)->minus($withdrawnPlan), $endPlan);
        // То же по точным остаткам, с поправкой на погрешность округления наличных.
        self::assertEquals(
            $startExact->plus($totals->receipts)->minus($withdrawnActual),
            $endExact->minus($document->actions->cashRoundingDrift),
        );
        // Банкомат со стороны банка: банковские поступления − снятие − изъятия из банка = изменение банка.
        self::assertEquals(
            $totals->bankReceipts->minus($document->actions->atmNet)->minus($bankWithdrawn),
            $bankChange,
        );
        self::assertTrue($document->actions->atmNet->isMultipleOf(self::STEP));
        // Снять и внести одновременно не предлагается.
        self::assertTrue(
            $document->actions->withdrawFromAtm()->isZero() || $document->actions->depositToAtm()->isZero(),
        );

        return $emptied;
    }
}

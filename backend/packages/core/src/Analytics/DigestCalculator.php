<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Calendar\Period;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\ComputedDocument;
use BudgetPlan\Core\Sheet\DocumentType;

final class DigestCalculator
{
    /**
     * Документ относится к периоду по своей дате. Отрезок между сверками — к периоду,
     * в котором он завершился.
     *
     * @param list<ComputedDocument> $documents документы бюджета по порядку номеров
     */
    public static function digest(array $documents, Period $period): PeriodDigest
    {
        $income = Money::zero();
        $storageReturns = Money::zero();
        $allocated = Money::zero();
        $allocatedByEnvelope = [];
        $toStorage = Money::zero();
        $toTarget = Money::zero();
        $savedGrowth = Money::zero();
        $sources = [];
        $purposes = [];
        $numbers = [];
        $initialBalance = Money::zero();

        foreach ($documents as $index => $document) {
            if (!$period->contains($document->date)) {
                continue;
            }
            $numbers[] = $index + 1;
            foreach ($document->receipts as $receipt) {
                $key = $receipt->kind->value . "\n" . $receipt->source;
                $sources[$key] = new SourceTotal(
                    $receipt->kind,
                    $receipt->source,
                    (isset($sources[$key]) ? $sources[$key]->amount : Money::zero())->plus($receipt->amount),
                );
            }
            $income = $income->plus($document->totals->income);
            $initialBalance = $initialBalance->plus($document->totals->initialBalance);
            $storageReturns = $storageReturns->plus($document->totals->storageReturns);
            $allocated = $allocated->plus($document->totals->receipts);
            $toStorage = $toStorage->plus($document->totals->withdrawnStoragePlan);
            $toTarget = $toTarget->plus($document->totals->withdrawnTargetPlan);

            foreach ($document->rows as $row) {
                foreach ($row->withdrawals as $withdrawal) {
                    $key = $withdrawal->kind->value . "\n" . $withdrawal->purpose;
                    $known = $purposes[$key] ?? null;
                    $purposes[$key] = new PurposeTotal(
                        $withdrawal->kind,
                        $withdrawal->purpose,
                        ($known?->plan ?? Money::zero())->plus($withdrawal->plan),
                        ($known?->actual ?? Money::zero())->plus($withdrawal->actual),
                    );
                }
                if (!$row->plus->isZero()) {
                    $allocatedByEnvelope[$row->envelopeId] = ($allocatedByEnvelope[$row->envelopeId] ?? Money::zero())
                        ->plus($row->plus);
                }
                // Начальные остатки — не прирост: это имущество, которое уже было.
                if ($document->type === DocumentType::Initial || !$row->type->countsAsSaved()) {
                    continue;
                }
                foreach ([$row->cash, $row->bank] as $place) {
                    $savedGrowth = $savedGrowth->plus($place->endPlan)->minus($place->accounted->plan);
                }
            }
        }

        $stretches = [];
        $consumption = Money::zero();
        $unaccountedInflow = Money::zero();
        $consumptionExact = Money::zero();
        $unaccountedInflowExact = Money::zero();
        foreach (ConsumptionEstimator::stretches($documents) as $stretch) {
            if (!$period->contains($stretch->to)) {
                continue;
            }
            $stretches[] = $stretch;
            $consumption = $consumption->plus($stretch->consumption);
            $unaccountedInflow = $unaccountedInflow->plus($stretch->unaccountedInflow);
            $consumptionExact = $consumptionExact->plus($stretch->consumptionExact);
            $unaccountedInflowExact = $unaccountedInflowExact->plus($stretch->unaccountedInflowExact);
        }

        return new PeriodDigest(
            $income,
            $storageReturns,
            $allocated,
            $allocatedByEnvelope,
            $toStorage,
            $toTarget,
            $stretches,
            $consumption,
            $unaccountedInflow,
            $savedGrowth,
            $savedGrowth->plus($toStorage)->minus($storageReturns),
            $consumptionExact,
            $unaccountedInflowExact,
            array_values($sources),
            array_values($purposes),
            $numbers,
            $initialBalance,
        );
    }
}

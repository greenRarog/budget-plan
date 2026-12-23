<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Sheet\ComputedDocument;
use BudgetPlan\Core\Sheet\DocumentType;

/**
 * Оценка потребления по отрезкам между сверками.
 *
 * Потрачено за отрезок = учтённые остатки перед сверкой минус сверенные. Учтённые
 * остатки уже включают поступления, изъятия и переводы после прошлой сверки,
 * поэтому доход следующей раскладки дважды не считается.
 */
final class ConsumptionEstimator
{
    /**
     * @param list<ComputedDocument> $documents документы бюджета по порядку номеров
     * @return list<Stretch>
     */
    public static function stretches(array $documents): array
    {
        $stretches = [];
        $previousReconciliation = null;
        foreach ($documents as $document) {
            if (!$document->type->reconciles()) {
                continue;
            }
            if ($document->type !== DocumentType::Initial && $previousReconciliation !== null) {
                $stretches[] = new Stretch(
                    $previousReconciliation,
                    $document->date,
                    $document->totals->consumption(),
                    $document->totals->unaccountedInflow(),
                    $document->totals->consumptionExact(),
                    $document->totals->unaccountedInflowExact(),
                    $document->totals->skippedPlaces,
                );
            }
            $previousReconciliation = $document->date;
        }

        return $stretches;
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Analytics;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Calendar\Period;
use BudgetPlan\Core\Sheet\ComputedDocument;
use BudgetPlan\Core\Tree\NodeTotals;

/**
 * Остатки по типам конвертов и их ход от документа к документу (R10).
 *
 * Конверт вне документа сохраняет прежний остаток, поэтому достаточно итогов строк.
 */
final class BalanceTimeline
{
    /**
     * @param list<ComputedDocument> $documents документы бюджета по порядку номеров
     * @return list<TimelinePoint>
     */
    public static function points(array $documents): array
    {
        $points = [];
        /** @var array<string, array{EnvelopeType, NodeTotals}> $envelopes */
        $envelopes = [];
        foreach ($documents as $index => $document) {
            foreach ($document->rows as $row) {
                $envelopes[$row->envelopeId] = [
                    $row->type,
                    NodeTotals::of($row->cash->endBalance(), $row->bank->endBalance()),
                ];
            }
            $byType = self::emptyByType();
            foreach ($envelopes as [$type, $totals]) {
                $byType[$type->value] = $byType[$type->value]->plus($totals);
            }
            $points[] = new TimelinePoint($index + 1, $document->date, $document->type, $byType);
        }

        return $points;
    }

    /**
     * Остатки на начало периода: после последнего документа, датированного раньше периода.
     *
     * @param list<TimelinePoint> $points
     */
    public static function opening(array $points, Period $period): ?TimelinePoint
    {
        $found = null;
        foreach ($points as $point) {
            if ($period->from !== null && $point->date->isBefore($period->from)) {
                $found = $point;
            }
        }

        return $found;
    }

    /**
     * Остатки на конец периода: после последнего документа, датированного не позже его конца.
     *
     * @param list<TimelinePoint> $points
     */
    public static function closing(array $points, Period $period): ?TimelinePoint
    {
        $found = null;
        foreach ($points as $point) {
            if ($period->to === null || !$point->date->isAfter($period->to)) {
                $found = $point;
            }
        }

        return $found;
    }

    /**
     * Текущие остатки по типам конвертов и местам хранения.
     *
     * @return array<string, NodeTotals> тип конверта => остатки; перечислены все типы
     */
    public static function byType(BudgetState $state): array
    {
        $byType = self::emptyByType();
        foreach ($state->envelopes as $envelope) {
            $byType[$envelope->type->value] = $byType[$envelope->type->value]
                ->plus(NodeTotals::of($envelope->cash, $envelope->bank));
        }

        return $byType;
    }

    /** @return array<string, NodeTotals> */
    private static function emptyByType(): array
    {
        $byType = [];
        foreach (EnvelopeType::cases() as $type) {
            $byType[$type->value] = NodeTotals::zero();
        }

        return $byType;
    }
}

<?php

namespace App\Ledger;

use App\Models\User;
use BudgetPlan\Core\Analytics\BalanceTimeline;
use BudgetPlan\Core\Analytics\DigestCalculator;
use BudgetPlan\Core\Analytics\PurposeTotal;
use BudgetPlan\Core\Analytics\SourceTotal;
use BudgetPlan\Core\Analytics\Stretch;
use BudgetPlan\Core\Analytics\TimelinePoint;
use BudgetPlan\Core\Calendar\Period;
use BudgetPlan\Core\Sheet\ComputedDocument;
use BudgetPlan\Core\Tree\NodeTotals;

/**
 * Отчёты владельца (R10): остатки по типам и ход накоплений для главной страницы,
 * дайджест за месяц, квартал, год и всё время. Все числа считает расчётное ядро
 * по зафиксированным документам, поэтому после изменения последнего листа отчёты
 * сразу показывают новую версию.
 */
final class ReportService
{
    public const array KINDS = ['month', 'quarter', 'year', 'all'];

    public function __construct(private readonly DocumentService $documents)
    {
    }

    /** @return array<string, mixed> */
    public function dashboard(User $user): array
    {
        [$data, $documents] = $this->documents->archive($user);

        return [
            'today' => now($data->settings['timezone'])->format('Y-m-d'),
            'byType' => self::byType(BalanceTimeline::byType($data->budgetState())),
            'timeline' => array_map(self::point(...), BalanceTimeline::points($documents)),
        ];
    }

    /**
     * @param 'month'|'quarter'|'year'|'all' $kind
     * @return array<string, mixed>
     */
    public function digest(User $user, string $kind, ?int $year, ?int $index): array
    {
        $period = match ($kind) {
            'month' => Period::month((int) $year, (int) $index),
            'quarter' => Period::quarter((int) $year, (int) $index),
            'year' => Period::year((int) $year),
            'all' => Period::allTime(),
        };
        [$data, $documents] = $this->documents->archive($user);
        $digest = DigestCalculator::digest($documents, $period);
        $points = BalanceTimeline::points($documents);

        $allocated = [];
        // Сначала конверты в порядке листа, затем те, которых в дереве уже нет.
        foreach ($data->tree->envelopes(true) as $node) {
            if (isset($digest->allocatedByEnvelope[$node->id])) {
                $allocated[] = [
                    'envelopeId' => $node->id,
                    'name' => $node->name,
                    'path' => $data->tree->path($node->id),
                    'type' => $node->type?->value,
                    'amount' => $digest->allocatedByEnvelope[$node->id]->kopecks,
                ];
            }
        }
        foreach ($digest->allocatedByEnvelope as $id => $amount) {
            if ($data->tree->node((string) $id) === null) {
                $allocated[] = ['envelopeId' => (string) $id, 'name' => null, 'path' => [], 'type' => null, 'amount' => $amount->kopecks];
            }
        }

        return [
            'period' => [
                'kind' => $kind,
                'year' => $kind === 'all' ? null : $year,
                'index' => in_array($kind, ['month', 'quarter'], true) ? $index : null,
                'from' => $period->from?->iso,
                'to' => $period->to?->iso,
            ],
            'today' => now($data->settings['timezone'])->format('Y-m-d'),
            'range' => $documents === [] ? null : [
                'first' => $documents[0]->date->iso,
                'last' => $documents[count($documents) - 1]->date->iso,
            ],
            'documents' => array_map(static fn (int $number): array => [
                'number' => $number,
                'date' => $documents[$number - 1]->date->iso,
                'type' => $documents[$number - 1]->type->value,
            ], $digest->documentNumbers),
            'opening' => self::balance(BalanceTimeline::opening($points, $period)),
            'closing' => self::balance(BalanceTimeline::closing($points, $period)),
            'initialBalance' => $digest->initialBalance->kopecks,
            'income' => $digest->income->kopecks,
            'storageReturns' => $digest->storageReturns->kopecks,
            'allocated' => $digest->allocated->kopecks,
            'sources' => array_map(static fn (SourceTotal $total): array => [
                'kind' => $total->kind->value,
                'source' => $total->source,
                'amount' => $total->amount->kopecks,
            ], $digest->sources),
            'allocatedByEnvelope' => $allocated,
            'withdrawnToStorage' => $digest->withdrawnToStorage->kopecks,
            'withdrawnToTarget' => $digest->withdrawnToTarget->kopecks,
            'purposes' => array_map(static fn (PurposeTotal $total): array => [
                'kind' => $total->kind->value,
                'purpose' => $total->purpose,
                'plan' => $total->plan->kopecks,
                'actual' => $total->actual->kopecks,
            ], $digest->purposes),
            'consumption' => [
                // До первой пары сверок оценить потребление нельзя: это не ноль, а отсутствие данных.
                'known' => $digest->hasConsumptionData(),
                'plan' => $digest->consumption->kopecks,
                'exact' => $digest->consumptionExact->kopecks,
                'unaccountedInflow' => $digest->unaccountedInflow->kopecks,
                'unaccountedInflowExact' => $digest->unaccountedInflowExact->kopecks,
                'stretches' => array_map(static fn (Stretch $stretch): array => [
                    'from' => $stretch->from->iso,
                    'to' => $stretch->to->iso,
                    'plan' => $stretch->consumption->kopecks,
                    'exact' => $stretch->consumptionExact->kopecks,
                    'unaccountedInflow' => $stretch->unaccountedInflow->kopecks,
                    'unaccountedInflowExact' => $stretch->unaccountedInflowExact->kopecks,
                    'skippedPlaces' => $stretch->skippedPlaces,
                ], $digest->stretches),
            ],
            'savedGrowth' => $digest->savedGrowth->kopecks,
            'saved' => $digest->saved->kopecks,
            'balanceChange' => $digest->balanceChange()->kopecks,
        ];
    }

    /** @return array<string, mixed> */
    private static function point(TimelinePoint $point): array
    {
        return [
            'number' => $point->number,
            'date' => $point->date->iso,
            'type' => $point->type->value,
            'saved' => self::pair($point->saved()),
            'total' => self::pair($point->total()),
        ];
    }

    /** @return ?array<string, mixed> */
    private static function balance(?TimelinePoint $point): ?array
    {
        return $point === null ? null : [
            'number' => $point->number,
            'date' => $point->date->iso,
            'saved' => self::pair($point->saved()),
            'total' => self::pair($point->total()),
            'byType' => self::byType($point->byType),
        ];
    }

    /**
     * @param array<string, NodeTotals> $byType
     * @return list<array<string, mixed>>
     */
    private static function byType(array $byType): array
    {
        $list = [];
        foreach ($byType as $type => $totals) {
            $list[] = [
                'type' => $type,
                'cashPlan' => $totals->cashPlan->kopecks,
                'cashExact' => $totals->cashExact->kopecks,
                'bankPlan' => $totals->bankPlan->kopecks,
                'bankExact' => $totals->bankExact->kopecks,
            ];
        }

        return $list;
    }

    /** @return array{plan: int, exact: int} */
    private static function pair(NodeTotals $totals): array
    {
        return ['plan' => $totals->plan()->kopecks, 'exact' => $totals->exact()->kopecks];
    }
}

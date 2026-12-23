<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Codec;

use BudgetPlan\Core\Actions\Action;
use BudgetPlan\Core\Actions\ActionPlan;
use BudgetPlan\Core\Notes\Notes;
use BudgetPlan\Core\Notes\NotesIssue;
use BudgetPlan\Core\Notes\RowNotes;
use BudgetPlan\Core\Sheet\Violation;

/** Запись списка действий, купюр и нарушений для показа и хранения. */
final class PlanCodec
{
    /** @return array<string, mixed> */
    public static function encode(ActionPlan $plan): array
    {
        $notes = $plan->notes;

        return [
            'matchesSheet' => $plan->matchesSheet,
            'actions' => array_map(static fn (Action $action): array => [
                'kind' => $action->kind->value,
                'plan' => $action->plan->kopecks,
                'actual' => $action->actual->kopecks,
                'envelopeId' => $action->envelopeId,
                'notes' => $action->notes === null ? null : self::notes($action->notes),
                'newNotes' => $action->newNotes === null ? null : self::notes($action->newNotes),
                'purpose' => $action->purpose,
                'withdrawalKind' => $action->withdrawalKind?->value,
            ], $plan->actions),
            'notes' => [
                'rows' => array_map(static fn (RowNotes $row): array => [
                    'envelopeId' => $row->envelopeId,
                    'takeOut' => self::notes($row->takeOut),
                    'putInExisting' => self::notes($row->putInExisting),
                    'putInNew' => self::notes($row->putInNew),
                ], $notes->rows),
                'atmWithdraw' => self::notes($notes->atmWithdraw),
                'atmWithdrawAmount' => $notes->atmWithdrawAmount->kopecks,
                'atmDeposit' => self::notes($notes->atmDeposit),
                'exchange' => $notes->exchange === null ? null : [
                    'give' => $notes->exchange->give === null ? null : self::notes($notes->exchange->give),
                    'receive' => self::notes($notes->exchange->receive),
                ],
                'issues' => array_map(static fn (NotesIssue $issue): array => [
                    'code' => $issue->code->value,
                    'envelopeId' => $issue->envelopeId,
                    'receiptIndex' => $issue->receiptIndex,
                ], $notes->issues),
            ],
        ];
    }

    /**
     * Купюры: номинал => количество, от крупных к мелким.
     *
     * @return array<string, int>
     */
    public static function notes(Notes $notes): array
    {
        $counts = [];
        foreach ($notes->counts as $value => $count) {
            $counts[(string) $value] = $count;
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    public static function violation(Violation $violation): array
    {
        return [
            'code' => $violation->code->value,
            'envelopeId' => $violation->envelopeId,
            'place' => $violation->place?->value,
            'amount' => $violation->amount?->kopecks,
            'detail' => $violation->detail,
        ];
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Actions;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Notes\NotesInput;
use BudgetPlan\Core\Notes\NotesPlanner;
use BudgetPlan\Core\Sheet\ComputedDocument;

/**
 * Список действий по документу (R08).
 *
 * Порядок выбран так, чтобы на основном счёте хватало денег на каждом шаге:
 * сначала всё, что на него приходит (переводы с целей, внесение наличных),
 * затем всё, что с него уходит (снятие, переводы на цели, изъятия).
 */
final class ActionPlanner
{
    public static function plan(ComputedDocument $document, NotesInput $input): ActionPlan
    {
        $notes = NotesPlanner::plan($document, $input);
        $actions = [];

        foreach ($notes->rows as $row) {
            if (!$row->takeOut->isEmpty()) {
                $amount = $row->takeOut->total();
                $actions[] = new Action(ActionKind::TakeFromEnvelope, $amount, $amount, $row->envelopeId, $row->takeOut);
            }
        }
        foreach ($document->actions->goalTransfers as $transfer) {
            if ($transfer->plan->isNegative()) {
                $actions[] = new Action(
                    ActionKind::TransferFromGoal,
                    $transfer->plan->negated(),
                    $transfer->actual->negated(),
                    $transfer->envelopeId,
                );
            }
        }
        if (!$notes->atmDeposit->isEmpty()) {
            $amount = $notes->atmDeposit->total();
            $actions[] = new Action(ActionKind::DepositCash, $amount, $amount, notes: $notes->atmDeposit);
        }
        if ($notes->atmWithdrawAmount->isPositive()) {
            $actions[] = new Action(
                ActionKind::WithdrawCash,
                $notes->atmWithdrawAmount,
                $notes->atmWithdrawAmount,
                notes: $notes->atmWithdraw,
            );
        }
        if ($notes->exchange !== null) {
            $amount = $notes->exchange->receive->total();
            $actions[] = new Action(
                ActionKind::ExchangeNotes,
                $amount,
                $amount,
                notes: $notes->exchange->give,
                newNotes: $notes->exchange->receive,
            );
        }
        foreach ($document->actions->goalTransfers as $transfer) {
            if ($transfer->plan->isPositive()) {
                $actions[] = new Action(ActionKind::TransferToGoal, $transfer->plan, $transfer->actual, $transfer->envelopeId);
            }
        }
        foreach ($notes->rows as $row) {
            $putIn = $row->putIn();
            if (!$putIn->isEmpty()) {
                $amount = $putIn->total();
                $actions[] = new Action(
                    ActionKind::PutIntoEnvelope,
                    $amount,
                    $amount,
                    $row->envelopeId,
                    $putIn,
                    $row->putInNew,
                );
            }
        }
        foreach ($document->rows as $row) {
            foreach ($row->withdrawals as $withdrawal) {
                $actions[] = new Action(
                    $withdrawal->place === Place::Cash ? ActionKind::WithdrawalFromCash : ActionKind::WithdrawalFromBank,
                    $withdrawal->plan,
                    $withdrawal->actual,
                    $row->envelopeId,
                    purpose: $withdrawal->purpose,
                    withdrawalKind: $withdrawal->kind,
                );
            }
        }
        if ($document->actions->mainLeavePlan !== null) {
            $actions[] = new Action(
                ActionKind::LeaveOnMain,
                $document->actions->mainLeavePlan,
                $document->actions->mainLeaveExact ?? Money::zero(),
            );
        }

        $netByNotes = $notes->atmWithdrawAmount->minus($notes->atmDeposit->total());

        return new ActionPlan($notes, $actions, $netByNotes->equals($document->actions->atmNet));
    }
}

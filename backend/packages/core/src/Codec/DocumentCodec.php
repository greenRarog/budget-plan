<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Codec;

use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Budget\PlaceBalance;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\ActionsSummary;
use BudgetPlan\Core\Sheet\ComputedDocument;
use BudgetPlan\Core\Sheet\ComputedPlace;
use BudgetPlan\Core\Sheet\ComputedRow;
use BudgetPlan\Core\Sheet\ComputedWithdrawal;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\GoalTransfer;
use BudgetPlan\Core\Sheet\Receipt;
use BudgetPlan\Core\Sheet\ReceiptKind;
use BudgetPlan\Core\Sheet\ReconciliationStatus;
use BudgetPlan\Core\Sheet\Totals;
use BudgetPlan\Core\Sheet\WithdrawalKind;

/**
 * Запись рассчитанного документа для хранения и показа. Деньги — целые копейки, даты — ГГГГ-ММ-ДД.
 *
 * Зафиксированный документ хранится вместе с результатом расчёта: история не меняется,
 * даже если формулы в будущем изменятся. Поля из раздела «для показа» выводятся из остальных
 * и при чтении не используются.
 */
final class DocumentCodec
{
    /** @return array<string, mixed> */
    public static function encode(ComputedDocument $document): array
    {
        $totals = $document->totals;
        $actions = $document->actions;

        return [
            'type' => $document->type->value,
            'date' => $document->date->iso,
            'note' => $document->note,
            'receipts' => array_map(static fn (Receipt $receipt): array => [
                'source' => $receipt->source,
                'amount' => $receipt->amount->kopecks,
                'place' => $receipt->place->value,
                'kind' => $receipt->kind->value,
                'alreadyCredited' => $receipt->alreadyCredited,
            ], $document->receipts),
            'rows' => array_map(self::row(...), $document->rows),
            'totals' => [
                'receipts' => $totals->receipts->kopecks,
                'income' => $totals->income->kopecks,
                'storageReturns' => $totals->storageReturns->kopecks,
                'cashReceipts' => $totals->cashReceipts->kopecks,
                'bankReceipts' => $totals->bankReceipts->kopecks,
                'distributed' => $totals->distributed->kopecks,
                'withdrawnStoragePlan' => $totals->withdrawnStoragePlan->kopecks,
                'withdrawnStorageActual' => $totals->withdrawnStorageActual->kopecks,
                'withdrawnTargetPlan' => $totals->withdrawnTargetPlan->kopecks,
                'withdrawnTargetActual' => $totals->withdrawnTargetActual->kopecks,
                'reconciliationSaldoPlan' => $totals->reconciliationSaldoPlan->kopecks,
                'reconciliationSaldoExact' => $totals->reconciliationSaldoExact->kopecks,
                'initialBalance' => $totals->initialBalance->kopecks,
                'reconciledPlaces' => $totals->reconciledPlaces,
                'skippedPlaces' => $totals->skippedPlaces,
                // Для показа.
                'remaining' => $totals->remaining()->kopecks,
                'consumption' => $totals->consumption()->kopecks,
                'consumptionExact' => $totals->consumptionExact()->kopecks,
                'unaccountedInflow' => $totals->unaccountedInflow()->kopecks,
                'unaccountedInflowExact' => $totals->unaccountedInflowExact()->kopecks,
            ],
            'actions' => [
                'atmNet' => $actions->atmNet->kopecks,
                'goalTransfers' => array_map(static fn (GoalTransfer $transfer): array => [
                    'envelopeId' => $transfer->envelopeId,
                    'plan' => $transfer->plan->kopecks,
                    'actual' => $transfer->actual->kopecks,
                ], $actions->goalTransfers),
                'mainLeavePlan' => $actions->mainLeavePlan?->kopecks,
                'mainLeaveExact' => $actions->mainLeaveExact?->kopecks,
                'cashRoundingDrift' => $actions->cashRoundingDrift->kopecks,
                'mainBalanceVerified' => $actions->mainBalanceVerified,
                // Для показа.
                'withdrawFromAtm' => $actions->withdrawFromAtm()->kopecks,
                'depositToAtm' => $actions->depositToAtm()->kopecks,
            ],
        ];
    }

    /** @param array<string, mixed> $data */
    public static function decode(array $data): ComputedDocument
    {
        $totals = $data['totals'];
        $actions = $data['actions'];
        $money = static fn (int $kopecks): Money => Money::ofKopecks($kopecks);

        return new ComputedDocument(
            DocumentType::from($data['type']),
            Day::of($data['date']),
            array_map(static fn (array $receipt): Receipt => new Receipt(
                $receipt['source'],
                $money($receipt['amount']),
                Place::from($receipt['place']),
                ReceiptKind::from($receipt['kind']),
                $receipt['alreadyCredited'],
            ), $data['receipts']),
            array_map(static fn (array $row): ComputedRow => new ComputedRow(
                $row['envelopeId'],
                EnvelopeType::from($row['type']),
                $row['isMain'],
                self::decodePlace($row['cash']),
                self::decodePlace($row['bank']),
                $money($row['plus']),
                $money($row['transfer']),
                $money($row['transferActual']),
                array_map(static fn (array $withdrawal): ComputedWithdrawal => new ComputedWithdrawal(
                    Place::from($withdrawal['place']),
                    WithdrawalKind::from($withdrawal['kind']),
                    $withdrawal['purpose'],
                    $money($withdrawal['plan']),
                    $money($withdrawal['actual']),
                ), $row['withdrawals']),
                $row['note'],
            ), $data['rows']),
            new Totals(
                $money($totals['receipts']),
                $money($totals['income']),
                $money($totals['storageReturns']),
                $money($totals['cashReceipts']),
                $money($totals['bankReceipts']),
                $money($totals['distributed']),
                $money($totals['withdrawnStoragePlan']),
                $money($totals['withdrawnStorageActual']),
                $money($totals['withdrawnTargetPlan']),
                $money($totals['withdrawnTargetActual']),
                $money($totals['reconciliationSaldoPlan']),
                $money($totals['reconciliationSaldoExact']),
                $money($totals['initialBalance']),
                $totals['reconciledPlaces'],
                $totals['skippedPlaces'],
            ),
            new ActionsSummary(
                $money($actions['atmNet']),
                array_map(static fn (array $transfer): GoalTransfer => new GoalTransfer(
                    $transfer['envelopeId'],
                    $money($transfer['plan']),
                    $money($transfer['actual']),
                ), $actions['goalTransfers']),
                $actions['mainLeavePlan'] === null ? null : $money($actions['mainLeavePlan']),
                $actions['mainLeaveExact'] === null ? null : $money($actions['mainLeaveExact']),
                $money($actions['cashRoundingDrift']),
                $actions['mainBalanceVerified'],
            ),
            $data['note'],
        );
    }

    /** @return array<string, mixed> */
    private static function row(ComputedRow $row): array
    {
        return [
            'envelopeId' => $row->envelopeId,
            'type' => $row->type->value,
            'isMain' => $row->isMain,
            'cash' => self::place($row->cash),
            'bank' => self::place($row->bank),
            'plus' => $row->plus->kopecks,
            'transfer' => $row->transfer->kopecks,
            'transferActual' => $row->transferActual->kopecks,
            'withdrawals' => array_map(static fn (ComputedWithdrawal $withdrawal): array => [
                'place' => $withdrawal->place->value,
                'kind' => $withdrawal->kind->value,
                'purpose' => $withdrawal->purpose,
                'plan' => $withdrawal->plan->kopecks,
                'actual' => $withdrawal->actual->kopecks,
            ], $row->withdrawals),
            'note' => $row->note,
            // Для показа: «сумма» бумажного листа.
            'sum' => $row->sum()->kopecks,
        ];
    }

    /** @return array<string, mixed> */
    private static function place(ComputedPlace $place): array
    {
        return [
            'accounted' => LedgerCodec::encodeBalance($place->accounted),
            'status' => $place->status->value,
            'startPlan' => $place->startPlan->kopecks,
            'startExact' => $place->startExact->kopecks,
            'change' => $place->change->kopecks,
            'withdrawnPlan' => $place->withdrawnPlan->kopecks,
            'withdrawnActual' => $place->withdrawnActual->kopecks,
            'endPlan' => $place->endPlan->kopecks,
            'endExact' => $place->endExact->kopecks,
            'emptied' => $place->emptied,
            'drift' => $place->drift->kopecks,
            'reconciledOn' => $place->reconciledOn?->iso,
            // Для показа: разница сверки.
            'differencePlan' => $place->differencePlan()->kopecks,
            'differenceExact' => $place->differenceExact()->kopecks,
        ];
    }

    /** @param array<string, mixed> $data */
    private static function decodePlace(array $data): ComputedPlace
    {
        $money = static fn (int $kopecks): Money => Money::ofKopecks($kopecks);

        return new ComputedPlace(
            LedgerCodec::decodeBalance($data['accounted']),
            ReconciliationStatus::from($data['status']),
            $money($data['startPlan']),
            $money($data['startExact']),
            $money($data['change']),
            $money($data['withdrawnPlan']),
            $money($data['withdrawnActual']),
            $money($data['endPlan']),
            $money($data['endExact']),
            $data['emptied'],
            $money($data['drift']),
            $data['reconciledOn'] === null ? null : Day::of($data['reconciledOn']),
        );
    }
}

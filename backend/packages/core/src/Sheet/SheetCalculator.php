<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeState;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Budget\PlaceBalance;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Money\Rounding;

/**
 * Расчёт листа раскладки. Чистая функция: состояние до документа и ввод дают
 * рассчитанный документ, список нарушений и состояние после.
 *
 * Формулы описаны в docs/calculations.md, раздел «Предлагаемая модель».
 */
final class SheetCalculator
{
    public static function calculate(BudgetState $before, DocumentInput $input, Day $today): CalculationResult
    {
        $type = $input->type;
        $violations = self::checkDocument($before, $input, $today);

        // Поступления.
        $cashReceipts = Money::zero();
        $bankReceipts = Money::zero();
        $income = Money::zero();
        $storageReturns = Money::zero();
        $credited = Money::zero();
        foreach ($input->receipts as $receipt) {
            if (!$receipt->amount->isPositive()) {
                $violations[] = new Violation(ViolationCode::ReceiptNotPositive);
                continue;
            }
            if ($type === DocumentType::Initial) {
                $violations[] = new Violation(ViolationCode::OperationNotAllowed, detail: 'receipt');
            } elseif ($type === DocumentType::Revision && $receipt->kind === ReceiptKind::Income) {
                $violations[] = new Violation(ViolationCode::OperationNotAllowed, detail: 'income');
            }
            if ($receipt->place === Place::Cash) {
                $cashReceipts = $cashReceipts->plus($receipt->amount);
            } else {
                $bankReceipts = $bankReceipts->plus($receipt->amount);
                if ($receipt->alreadyCredited) {
                    $credited = $credited->plus($receipt->amount);
                }
            }
            if ($receipt->kind === ReceiptKind::Income) {
                $income = $income->plus($receipt->amount);
            } else {
                $storageReturns = $storageReturns->plus($receipt->amount);
            }
        }
        if (($type === DocumentType::Full || $type === DocumentType::Quick) && $input->receipts === []) {
            $violations[] = new Violation(ViolationCode::ReceiptRequired);
        }

        // Строки ввода по конвертам.
        $inputRows = [];
        foreach ($input->rows as $row) {
            if ($before->envelope($row->envelopeId) === null) {
                $violations[] = new Violation(ViolationCode::UnknownEnvelope, $row->envelopeId);
                continue;
            }
            if (isset($inputRows[$row->envelopeId])) {
                $violations[] = new Violation(ViolationCode::DuplicateRow, $row->envelopeId);
                continue;
            }
            $inputRows[$row->envelopeId] = $row;
        }

        // Первый проход: сверка и движения всех мест, кроме основного счёта.
        // Основной счёт считается последним: на него ложится расхождение опустошённых банковских целей.
        $drafts = [];
        $bankDriftToMain = Money::zero();
        $cashDrift = Money::zero();
        $anyTransfer = false;
        foreach ($before->envelopes as $envelope) {
            $row = $inputRows[$envelope->id] ?? null;
            if ($row === null) {
                if ($type === DocumentType::Quick) {
                    continue;
                }
                $row = RowInput::untouched($envelope->id);
            }
            $isMain = $envelope->id === $before->mainEnvelopeId;
            array_push($violations, ...self::checkRow($type, $row));

            $withdrawnCash = Money::zero();
            $withdrawnBank = Money::zero();
            foreach ($row->withdrawals as $withdrawal) {
                if ($withdrawal->place === Place::Cash) {
                    $withdrawnCash = $withdrawnCash->plus($withdrawal->amount->positivePart());
                } else {
                    $withdrawnBank = $withdrawnBank->plus($withdrawal->amount->positivePart());
                }
            }

            $cashStart = self::reconcile($envelope, Place::Cash, $row->cash, Money::zero(), $input->date, $violations);
            $bankStart = self::reconcile(
                $envelope,
                Place::Bank,
                $row->bank,
                $isMain ? $credited : Money::zero(),
                $input->date,
                $violations,
            );

            // Наличные: приходит положительный плюс и возврат из банка, уходит отрицательный плюс и перенос в банк.
            $cashIn = $row->plus->positivePart()->plus($row->transfer->negativePart());
            $cashOut = $row->plus->negativePart()->plus($row->transfer->positivePart());
            $cash = self::settle($cashStart, $cashIn, $cashOut, $withdrawnCash, true, Money::zero());
            $cashDrift = $cashDrift->plus($cash['driftToBudget']);

            $bankIn = $row->transfer->positivePart();
            $bankOut = $row->transfer->negativePart();
            $bank = $isMain
                ? null
                : self::settle($bankStart, $bankIn, $bankOut, $withdrawnBank, true, Money::zero());
            if ($bank !== null) {
                $bankDriftToMain = $bankDriftToMain->plus($bank['driftToBudget']);
            }
            if (!$row->transfer->isZero()) {
                $anyTransfer = true;
            }

            $drafts[] = [
                'envelope' => $envelope,
                'row' => $row,
                'isMain' => $isMain,
                'cashStart' => $cashStart,
                'bankStart' => $bankStart,
                'cash' => $cash,
                'bank' => $bank,
                'bankIn' => $bankIn,
                'bankOut' => $bankOut,
                'withdrawnBank' => $withdrawnBank,
            ];
        }

        // Второй проход: основной счёт и сборка строк.
        $rows = [];
        $goalTransfers = [];
        $mainRow = null;
        foreach ($drafts as $draft) {
            $envelope = $draft['envelope'];
            $row = $draft['row'];
            $bank = $draft['bank'] ?? self::settle(
                $draft['bankStart'],
                $draft['bankIn'],
                $draft['bankOut'],
                $draft['withdrawnBank'],
                false,
                $bankDriftToMain,
            );

            foreach ([[Place::Cash, $draft['cash']], [Place::Bank, $bank]] as [$place, $settled]) {
                if ($settled['endPlan']->isNegative()) {
                    $violations[] = new Violation(
                        ViolationCode::PlanBelowZero,
                        $envelope->id,
                        $place,
                        $settled['availablePlan'],
                    );
                } elseif ($settled['endExact']->isNegative()) {
                    $violations[] = new Violation(
                        ViolationCode::ExactInsufficient,
                        $envelope->id,
                        $place,
                        $settled['availableExact'],
                    );
                }
            }
            if (!$draft['cash']['endPlan']->isMultipleOf(Rounding::STEP_KOPECKS)) {
                $violations[] = new Violation(ViolationCode::CashNotMultipleOfStep, $envelope->id, Place::Cash);
            }

            // Фактический перенос отличается от планового, только когда банковская цель опустошена целиком.
            $transferActual = $row->transfer;
            if ($row->transfer->isNegative() && $bank['emptied']) {
                $transferActual = $row->transfer->plus($bank['driftToBudget']);
            }

            $computed = new ComputedRow(
                $envelope->id,
                $envelope->type,
                $draft['isMain'],
                self::place($envelope->cash, $draft['cashStart'], $draft['cash']),
                self::place($envelope->bank, $draft['bankStart'], $bank),
                $row->plus,
                $row->transfer,
                $transferActual,
                self::withdrawals($row, $draft['cash'], $bank),
                $row->note,
            );
            $rows[] = $computed;
            if ($draft['isMain']) {
                $mainRow = $computed;
            } elseif (!$row->transfer->isZero()) {
                $goalTransfers[] = new GoalTransfer($envelope->id, $row->transfer, $transferActual);
            }
        }

        $totals = self::totals($type, $rows, $income, $storageReturns, $cashReceipts, $bankReceipts);

        if (!$totals->remaining()->isZero()) {
            $violations[] = new Violation(ViolationCode::NotFullyDistributed, amount: $totals->remaining());
        }

        // Снять за вычетом внесения = сумма по строкам (плюс − перенос) − поступления наличными.
        $atmNet = $cashReceipts->negated();
        foreach ($rows as $row) {
            $atmNet = $atmNet->plus($row->plus)->minus($row->transfer);
        }
        if ($totals->remaining()->isZero() && !$atmNet->isMultipleOf(Rounding::STEP_KOPECKS)) {
            $violations[] = new Violation(ViolationCode::AtmNotMultipleOfStep, amount: $atmNet);
        }
        if ($before->mainEnvelopeId === null && ($bankReceipts->isPositive() || $anyTransfer)) {
            $violations[] = new Violation(ViolationCode::MainEnvelopeRequired);
        }

        $actions = new ActionsSummary(
            $atmNet,
            $goalTransfers,
            $mainRow?->bank->endPlan,
            $mainRow?->bank->endExact,
            $cashDrift,
            $mainRow !== null && $mainRow->bank->isReconciled(),
        );
        $document = new ComputedDocument($type, $input->date, $input->receipts, $rows, $totals, $actions, $input->note);

        return new CalculationResult(
            $document,
            $violations,
            $violations === [] ? self::stateAfter($before, $document) : null,
        );
    }

    /** @return list<Violation> */
    private static function checkDocument(BudgetState $before, DocumentInput $input, Day $today): array
    {
        $violations = [];
        if ($before->lastDocumentDate === null) {
            if ($input->type !== DocumentType::Initial) {
                $violations[] = new Violation(ViolationCode::FirstMustBeInitial);
            }
        } else {
            if ($input->type === DocumentType::Initial) {
                $violations[] = new Violation(ViolationCode::InitialNotFirst);
            }
            if ($input->date->isBefore($before->lastDocumentDate)) {
                $violations[] = new Violation(ViolationCode::DateBeforePrevious);
            }
        }
        if ($input->date->isAfter($today)) {
            $violations[] = new Violation(ViolationCode::DateInFuture);
        }

        return $violations;
    }

    /**
     * Что разрешено строке в документе этого вида (F06).
     *
     * @return list<Violation>
     */
    private static function checkRow(DocumentType $type, RowInput $row): array
    {
        $violations = [];
        $id = $row->envelopeId;

        foreach ($row->withdrawals as $withdrawal) {
            if (!$withdrawal->amount->isPositive()) {
                $violations[] = new Violation(ViolationCode::WithdrawalNotPositive, $id, $withdrawal->place);
            }
            if (trim($withdrawal->purpose) === '') {
                $violations[] = new Violation(ViolationCode::WithdrawalPurposeRequired, $id, $withdrawal->place);
            }
        }

        if ($type === DocumentType::Initial) {
            if (!$row->plus->isZero() || !$row->transfer->isZero() || $row->withdrawals !== []) {
                $violations[] = new Violation(ViolationCode::OperationNotAllowed, $id, detail: 'movement');
            }
        }

        if ($type === DocumentType::Quick) {
            $reconciled = $row->cash->status !== ReconciliationStatus::Skipped
                || $row->bank->status !== ReconciliationStatus::Skipped;
            if ($reconciled) {
                $violations[] = new Violation(ViolationCode::OperationNotAllowed, $id, detail: 'reconciliation');
            }
            if ($row->withdrawals !== []) {
                $violations[] = new Violation(ViolationCode::OperationNotAllowed, $id, detail: 'withdrawal');
            }
            // Быстрая раскладка только пополняет: ни наличные, ни банк конверта не уменьшаются.
            $decreases = $row->plus->isNegative()
                || $row->transfer->isNegative()
                || $row->plus->minus($row->transfer)->isNegative();
            if ($decreases) {
                $violations[] = new Violation(ViolationCode::OperationNotAllowed, $id, detail: 'decrease');
            }
        }

        return $violations;
    }

    /**
     * Сверка одного места. Возвращает остаток, с которого начинается раскладка.
     *
     * @param Money $credited уже зачисленные банковские поступления; вычитаются из видимого баланса основного счёта
     * @param list<Violation> $violations
     * @return array{status: ReconciliationStatus, plan: Money, exact: Money, reconciledOn: ?Day}
     */
    private static function reconcile(
        EnvelopeState $envelope,
        Place $place,
        Reconciliation $reconciliation,
        Money $credited,
        Day $date,
        array &$violations,
    ): array {
        $accounted = $envelope->balance($place);

        if ($reconciliation->status === ReconciliationStatus::Skipped) {
            return [
                'status' => ReconciliationStatus::Skipped,
                'plan' => $accounted->plan,
                'exact' => $accounted->exact,
                'reconciledOn' => $accounted->reconciledOn,
            ];
        }
        if ($reconciliation->status === ReconciliationStatus::Confirmed || $reconciliation->entered === null) {
            return [
                'status' => ReconciliationStatus::Confirmed,
                'plan' => $accounted->plan,
                'exact' => $accounted->exact,
                'reconciledOn' => $date,
            ];
        }

        $entered = $reconciliation->entered;
        if ($entered->isNegative()) {
            $violations[] = new Violation(ViolationCode::NegativeBalanceEntered, $envelope->id, $place);
            $entered = Money::zero();
        }
        // Остаток до дохода может оказаться ниже нуля, если часть зачисленного уже потрачена.
        $exact = $entered->minus($credited);

        return [
            'status' => ReconciliationStatus::Entered,
            'plan' => Rounding::toNearestStep($exact),
            'exact' => $exact,
            'reconciledOn' => $date,
        ];
    }

    /**
     * Движение денег одного места по плану и по точному остатку.
     *
     * @param array{status: ReconciliationStatus, plan: Money, exact: Money, reconciledOn: ?Day} $start
     * @param Money $in приход из бюджета
     * @param Money $out уход в бюджет
     * @param Money $withdrawn изъятия за пределы бюджета
     * @param bool $mayEmpty действует ли правило опустошения; для основного счёта нет
     * @param Money $absorbedDrift расхождение чужих опустошённых мест, которое ложится на это место
     * @return array{change: Money, endPlan: Money, endExact: Money, emptied: bool, drift: Money,
     *               driftToBudget: Money, withdrawnPlan: Money, withdrawnActual: Money,
     *               availablePlan: Money, availableExact: Money}
     */
    private static function settle(
        array $start,
        Money $in,
        Money $out,
        Money $withdrawn,
        bool $mayEmpty,
        Money $absorbedDrift,
    ): array {
        $change = $in->minus($out)->minus($withdrawn);
        $endPlan = $start['plan']->plus($change);
        $result = [
            'change' => $change,
            'endPlan' => $endPlan,
            'endExact' => $start['exact']->plus($change)->minus($absorbedDrift),
            'emptied' => false,
            'drift' => Money::zero(),
            'driftToBudget' => Money::zero(),
            'withdrawnPlan' => $withdrawn,
            'withdrawnActual' => $withdrawn,
            'availablePlan' => $start['plan']->plus($in),
            'availableExact' => $start['exact']->plus($in)->minus($absorbedDrift),
        ];

        if ($mayEmpty && $endPlan->isZero() && $change->isNegative()) {
            // Место опустошено целиком: уходит весь точный остаток, а не плановая сумма.
            $drift = $start['plan']->minus($start['exact']);
            $withdrawnActual = $withdrawn->isPositive()
                ? $withdrawn->minus($drift)->positivePart()
                : Money::zero();
            $result['emptied'] = true;
            $result['endExact'] = Money::zero();
            $result['drift'] = $drift;
            $result['withdrawnActual'] = $withdrawnActual;
            // Что не покрыли изъятия, остаётся расхождением внутри бюджета.
            $result['driftToBudget'] = $drift->minus($withdrawn->minus($withdrawnActual));
        }

        return $result;
    }

    /**
     * @param array{status: ReconciliationStatus, plan: Money, exact: Money, reconciledOn: ?Day} $start
     * @param array<string, mixed> $settled
     */
    private static function place(PlaceBalance $accounted, array $start, array $settled): ComputedPlace
    {
        return new ComputedPlace(
            $accounted,
            $start['status'],
            $start['plan'],
            $start['exact'],
            $settled['change'],
            $settled['withdrawnPlan'],
            $settled['withdrawnActual'],
            $settled['endPlan'],
            $settled['endExact'],
            $settled['emptied'],
            $settled['drift'],
            $start['reconciledOn'],
        );
    }

    /**
     * Фактические суммы изъятий: расхождение опустошённого места снимается с изъятий по порядку.
     *
     * @param array<string, mixed> $cash
     * @param array<string, mixed> $bank
     * @return list<ComputedWithdrawal>
     */
    private static function withdrawals(RowInput $row, array $cash, array $bank): array
    {
        $adjustment = [
            Place::Cash->value => $cash['withdrawnPlan']->minus($cash['withdrawnActual']),
            Place::Bank->value => $bank['withdrawnPlan']->minus($bank['withdrawnActual']),
        ];

        $computed = [];
        foreach ($row->withdrawals as $withdrawal) {
            $plan = $withdrawal->amount->positivePart();
            $left = $adjustment[$withdrawal->place->value];
            if ($left->isNegative()) {
                // Точный остаток больше планового: излишек уходит с первым изъятием.
                $actual = $plan->minus($left);
                $left = Money::zero();
            } else {
                $actual = $plan->minus($left)->positivePart();
                $left = $left->minus($plan->minus($actual));
            }
            $adjustment[$withdrawal->place->value] = $left;
            $computed[] = new ComputedWithdrawal(
                $withdrawal->place,
                $withdrawal->kind,
                $withdrawal->purpose,
                $plan,
                $actual,
            );
        }

        return $computed;
    }

    /** @param list<ComputedRow> $rows */
    private static function totals(
        DocumentType $type,
        array $rows,
        Money $income,
        Money $storageReturns,
        Money $cashReceipts,
        Money $bankReceipts,
    ): Totals {
        $distributed = Money::zero();
        $storagePlan = Money::zero();
        $storageActual = Money::zero();
        $targetPlan = Money::zero();
        $targetActual = Money::zero();
        $saldoPlan = Money::zero();
        $saldoExact = Money::zero();
        $initialBalance = Money::zero();
        $reconciledPlaces = 0;
        $skippedPlaces = 0;

        foreach ($rows as $row) {
            $distributed = $distributed->plus($row->plus);
            foreach ($row->withdrawals as $withdrawal) {
                if ($withdrawal->kind === WithdrawalKind::Storage) {
                    $storagePlan = $storagePlan->plus($withdrawal->plan);
                    $storageActual = $storageActual->plus($withdrawal->actual);
                } else {
                    $targetPlan = $targetPlan->plus($withdrawal->plan);
                    $targetActual = $targetActual->plus($withdrawal->actual);
                }
            }
            if (!$type->reconciles()) {
                continue;
            }
            foreach ([$row->cash, $row->bank] as $place) {
                if (!$place->isReconciled()) {
                    $skippedPlaces++;
                    continue;
                }
                $reconciledPlaces++;
                if ($type === DocumentType::Initial) {
                    $initialBalance = $initialBalance->plus($place->startPlan);
                } else {
                    $saldoPlan = $saldoPlan->minus($place->differencePlan());
                    $saldoExact = $saldoExact->minus($place->differenceExact());
                }
            }
        }

        return new Totals(
            $cashReceipts->plus($bankReceipts),
            $income,
            $storageReturns,
            $cashReceipts,
            $bankReceipts,
            $distributed,
            $storagePlan,
            $storageActual,
            $targetPlan,
            $targetActual,
            $saldoPlan,
            $saldoExact,
            $initialBalance,
            $reconciledPlaces,
            $skippedPlaces,
        );
    }

    private static function stateAfter(BudgetState $before, ComputedDocument $document): BudgetState
    {
        $envelopes = [];
        foreach ($before->envelopes as $envelope) {
            $row = $document->row($envelope->id);
            $envelopes[] = $row === null
                ? $envelope
                : new EnvelopeState(
                    $envelope->id,
                    $envelope->type,
                    $row->cash->endBalance(),
                    $row->bank->endBalance(),
                );
        }

        return new BudgetState($envelopes, $before->mainEnvelopeId, $document->date);
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

/** Причины, по которым документ нельзя зафиксировать. */
enum ViolationCode: string
{
    case DateBeforePrevious = 'date_before_previous';
    case DateInFuture = 'date_in_future';
    case FirstMustBeInitial = 'first_must_be_initial';
    case InitialNotFirst = 'initial_not_first';
    case ReceiptRequired = 'receipt_required';
    case ReceiptNotPositive = 'receipt_not_positive';
    /** Операция не разрешена этому виду документа; подробность в поле detail. */
    case OperationNotAllowed = 'operation_not_allowed';
    case UnknownEnvelope = 'unknown_envelope';
    case DuplicateRow = 'duplicate_row';
    /** Введён остаток ниже нуля: долги запрещены (R03). */
    case NegativeBalanceEntered = 'negative_balance_entered';
    case WithdrawalNotPositive = 'withdrawal_not_positive';
    case WithdrawalPurposeRequired = 'withdrawal_purpose_required';
    /** Сумма плюсов не равна поступлениям; amount — сколько осталось распределить. */
    case NotFullyDistributed = 'not_fully_distributed';
    /** Итог места по плану ниже нуля; amount — сколько доступно по плану. */
    case PlanBelowZero = 'plan_below_zero';
    /** По точному остатку денег не хватает; amount — сколько доступно на деле. */
    case ExactInsufficient = 'exact_insufficient';
    case CashNotMultipleOfStep = 'cash_not_multiple_of_step';
    case AtmNotMultipleOfStep = 'atm_not_multiple_of_step';
    case MainEnvelopeRequired = 'main_envelope_required';
}

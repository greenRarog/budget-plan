<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Actions;

/** Шаги, которые пользователь выполняет руками. Значения идут в порядке выполнения. */
enum ActionKind: string
{
    /** Вынуть купюры из конверта. */
    case TakeFromEnvelope = 'take_from_envelope';
    /** Перевести с банковской цели на основной счёт. */
    case TransferFromGoal = 'transfer_from_goal';
    /** Внести наличные на основной счёт. */
    case DepositCash = 'deposit_cash';
    /** Снять наличные с основного счёта. */
    case WithdrawCash = 'withdraw_cash';
    /** Разменять часть снятого на мелкие купюры. */
    case ExchangeNotes = 'exchange_notes';
    /** Перевести с основного счёта на банковскую цель. */
    case TransferToGoal = 'transfer_to_goal';
    /** Положить купюры в конверт. */
    case PutIntoEnvelope = 'put_into_envelope';
    /** Изъятие наличных из конверта за пределы бюджета. */
    case WithdrawalFromCash = 'withdrawal_from_cash';
    /** Изъятие с банковской цели или основного счёта за пределы бюджета. */
    case WithdrawalFromBank = 'withdrawal_from_bank';
    /** Сколько остаётся на основном счёте: для сверки с банком. */
    case LeaveOnMain = 'leave_on_main';
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/** Замечания к плану купюр. Фиксацию документа они не запрещают (F13). */
enum NotesIssueCode: string
{
    /** Номиналы вынимаемых купюр не указаны: принят набор от крупных к мелким. */
    case ReleasedNotesAssumed = 'released_notes_assumed';
    /** Указанные купюры не дают нужной суммы: принят набор от крупных к мелким. */
    case ReleasedNotesMismatch = 'released_notes_mismatch';
    case ReceiptNotesAssumed = 'receipt_notes_assumed';
    case ReceiptNotesMismatch = 'receipt_notes_mismatch';
    /** Банкомат не выдаёт нужные купюры: часть суммы придётся разменять. */
    case ExchangeNeeded = 'exchange_needed';
    /** Сумму снятия не набрать разрешёнными номиналами банкомата. */
    case AtmAmountUnavailable = 'atm_amount_unavailable';
    /** В документе есть суммы не кратные 500 ₽: мелочь перекладывается вручную. */
    case SmallChange = 'small_change';
}

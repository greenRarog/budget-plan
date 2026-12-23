// Лист в том виде, в каком его набирает человек, и его перевод в форму для сервера.
// Расчёт делает сервер. Здесь только сборка формы и сумма «осталось распределить» по ходу ввода.

import type {
  BudgetNode,
  BudgetSummary,
  DocumentType,
  NoteCounts,
  Place,
  ReceiptKind,
  StoredDocument,
  WireForm,
  WithdrawalKind,
} from './api';
import { formatMoney, kopecksOrZero } from './money';

/** Количество купюр по номиналам, как набрано: номинал → текст. */
export type NoteText = Record<string, string>;

export type SheetReceipt = {
  source: string;
  amount: string;
  place: Place;
  kind: ReceiptKind;
  alreadyCredited: boolean;
  notes: NoteText;
};

export type SheetRow = {
  envelopeId: string;
  /** Остаток, как он стоит в поле. Не тронут — подтверждён, изменён — введён заново, стёрт — не сверялся. */
  cash: string;
  bank: string;
  /** Остаток по учёту, подставленный в поле при открытии листа. */
  cashInitial: string;
  bankInitial: string;
  plus: string;
  transfer: string;
  /** Примечание к строке: печатается под названием конверта. В черновиках прежнего вида его нет. */
  note?: string;
};

export type SheetWithdrawal = {
  envelopeId: string;
  place: Place;
  kind: WithdrawalKind;
  amount: string;
  purpose: string;
};

export type SheetState = {
  type: DocumentType;
  date: string;
  note: string;
  receipts: SheetReceipt[];
  rows: SheetRow[];
  withdrawals: SheetWithdrawal[];
  atmDenominations: number[];
  released: Record<string, NoteText>;
};

export type Columns = { balances: boolean; movement: boolean; receipts: boolean; withdrawals: boolean };

/** Какие части листа есть у каждого вида документа. */
export function columns(type: DocumentType): Columns {
  return {
    balances: type !== 'quick',
    movement: type !== 'initial',
    receipts: type !== 'initial',
    withdrawals: type === 'full' || type === 'revision',
  };
}

export function activeEnvelopes(budget: BudgetSummary): BudgetNode[] {
  return budget.tree.filter((node) => node.kind === 'envelope' && !node.archived);
}

export function emptyReceipt(type: DocumentType): SheetReceipt {
  return {
    source: '',
    amount: '',
    place: 'bank',
    // В ревизии доходов нет: поступлением может быть только возврат из хранения.
    kind: type === 'revision' ? 'storage_return' : 'income',
    alreadyCredited: true,
    notes: {},
  };
}

function freshRow(node: BudgetNode): SheetRow {
  const cash = formatMoney(node.totals.cashPlan);
  const bank = formatMoney(node.totals.bankPlan);
  return { envelopeId: node.id, cash, bank, cashInitial: cash, bankInitial: bank, plus: '', transfer: '', note: '' };
}

/** Новый лист: строки всех действующих конвертов в порядке дерева, остатки подставлены из учёта. */
export function newSheet(budget: BudgetSummary, type: DocumentType): SheetState {
  return {
    type,
    date: budget.today,
    note: '',
    receipts: type === 'full' || type === 'quick' ? [emptyReceipt(type)] : [],
    rows: activeEnvelopes(budget).map(freshRow),
    withdrawals: [],
    atmDenominations: [...budget.settings.atmDenominations],
    released: {},
  };
}

function countsToText(counts: NoteCounts | undefined): NoteText {
  const text: NoteText = {};
  for (const [value, count] of Object.entries(counts ?? {})) {
    text[value] = String(count);
  }
  return text;
}

/** Последний документ, открытый для изменения: поля заполнены так, как были набраны. */
export function sheetFromStored(stored: StoredDocument, budget: BudgetSummary): SheetState {
  const form = stored.form;
  const typed = new Map(form.rows.map((row) => [row.envelopeId, row]));
  const computed = new Map(stored.document.rows.map((row) => [row.envelopeId, row]));
  const place = (input: { status: string; amount?: string } | undefined, initial: string): string => {
    if (input === undefined || input.status === 'skipped') {
      return '';
    }
    return input.status === 'entered' ? (input.amount ?? '') : initial;
  };

  const rows = activeEnvelopes(budget).map((node): SheetRow => {
    const row = typed.get(node.id);
    const before = computed.get(node.id);
    if (row === undefined || before === undefined) {
      // Конверта в документе не было: его остаток документ не менял.
      return form.type === 'quick' ? freshRow(node) : { ...freshRow(node), cash: '', bank: '' };
    }
    const cashInitial = formatMoney(before.cash.accounted.plan);
    const bankInitial = formatMoney(before.bank.accounted.plan);
    return {
      envelopeId: node.id,
      cash: place(row.cash, cashInitial),
      bank: place(row.bank, bankInitial),
      cashInitial,
      bankInitial,
      plus: row.plus ?? '',
      transfer: row.transfer ?? '',
      note: row.note ?? '',
    };
  });

  const receiptNotes = (form.notes?.receipts ?? {}) as Record<string, NoteCounts>;
  const released = (form.notes?.released ?? {}) as Record<string, NoteCounts>;

  return {
    type: form.type,
    date: form.date,
    note: form.note ?? '',
    receipts: form.receipts.map((receipt, index) => ({ ...receipt, notes: countsToText(receiptNotes[String(index)]) })),
    rows,
    withdrawals: form.rows.flatMap((row) =>
      row.withdrawals.map((withdrawal) => ({ envelopeId: row.envelopeId, ...withdrawal })),
    ),
    atmDenominations: form.notes?.atmDenominations ?? [...budget.settings.atmDenominations],
    released: Object.fromEntries(Object.entries(released).map(([id, counts]) => [id, countsToText(counts)])),
  };
}

/**
 * Черновик, продолженный позже: конверты и остатки берутся из нынешнего бюджета.
 * Нетронутый остаток заменяется свежим, набранное человеком сохраняется.
 */
export function rebase(draft: SheetState, budget: BudgetSummary): SheetState {
  const old = new Map(draft.rows.map((row) => [row.envelopeId, row]));
  const rows = activeEnvelopes(budget).map((node): SheetRow => {
    const fresh = freshRow(node);
    const row = old.get(node.id);
    if (row === undefined) {
      return fresh;
    }
    return {
      ...fresh,
      cash: row.cash === row.cashInitial ? fresh.cash : row.cash,
      bank: row.bank === row.bankInitial ? fresh.bank : row.bank,
      plus: row.plus,
      transfer: row.transfer,
      note: row.note ?? '',
    };
  });
  const known = new Set(rows.map((row) => row.envelopeId));
  return {
    ...draft,
    rows,
    withdrawals: draft.withdrawals.filter((withdrawal) => known.has(withdrawal.envelopeId)),
    released: Object.fromEntries(Object.entries(draft.released).filter(([id]) => known.has(id))),
  };
}

function blank(text: string): boolean {
  return text.trim() === '';
}

/**
 * Можно ли дать строке примечание. В быстром пополнении на сервер уходят только строки с суммой:
 * примечание к пустой строке потерялось бы, поэтому поле для него не показывается.
 */
export function canAnnotate(type: DocumentType, row: SheetRow): boolean {
  return type !== 'quick' || !(blank(row.plus) && blank(row.transfer));
}

function placeInput(value: string, initial: string): { status: 'confirmed' | 'entered' | 'skipped'; amount?: string } {
  if (blank(value)) {
    return { status: 'skipped' };
  }
  return value === initial ? { status: 'confirmed' } : { status: 'entered', amount: value };
}

function counts(text: NoteText | undefined): NoteCounts {
  const result: NoteCounts = {};
  for (const [value, count] of Object.entries(text ?? {})) {
    const number = Number.parseInt(count, 10);
    if (Number.isFinite(number) && number > 0) {
      result[value] = number;
    }
  }
  return result;
}

export type Wire = {
  form: WireForm;
  /** Переводит адрес ошибки из ответа сервера («rows.2.plus») в поле на экране («row:<конверт>:plus»). */
  locate: (path: string) => string | null;
};

/** Собирает форму для сервера. Пустые строки поступлений и изъятий не отправляются. */
export function toWire(state: SheetState): Wire {
  const has = columns(state.type);
  const receiptIndex: number[] = [];
  const receipts: WireForm['receipts'] = [];
  const receiptNotes: Record<string, NoteCounts> = {};
  if (has.receipts) {
    state.receipts.forEach((receipt, index) => {
      if (blank(receipt.source) && blank(receipt.amount)) {
        return;
      }
      const notes = receipt.place === 'cash' ? counts(receipt.notes) : {};
      if (Object.keys(notes).length > 0) {
        receiptNotes[String(receipts.length)] = notes;
      }
      receiptIndex.push(index);
      receipts.push({
        source: receipt.source,
        amount: receipt.amount,
        place: receipt.place,
        kind: receipt.kind,
        // Наличные уже на руках; отметка имеет смысл только для банка.
        alreadyCredited: receipt.place === 'cash' ? true : receipt.alreadyCredited,
      });
    });
  }

  const withdrawalsOf = new Map<string, Array<{ index: number; item: SheetWithdrawal }>>();
  if (has.withdrawals) {
    state.withdrawals.forEach((item, index) => {
      if (blank(item.amount) && blank(item.purpose)) {
        return;
      }
      withdrawalsOf.set(item.envelopeId, [...(withdrawalsOf.get(item.envelopeId) ?? []), { index, item }]);
    });
  }

  const rowIds: string[] = [];
  const withdrawalIndex: number[][] = [];
  const rows: WireForm['rows'] = [];
  for (const row of state.rows) {
    const withdrawals = withdrawalsOf.get(row.envelopeId) ?? [];
    const moves = has.movement && !(blank(row.plus) && blank(row.transfer));
    // Быстрое пополнение трогает только выбранные конверты; в остальных листах участвуют все.
    if (state.type === 'quick' && !moves) {
      continue;
    }
    rowIds.push(row.envelopeId);
    withdrawalIndex.push(withdrawals.map((entry) => entry.index));
    rows.push({
      envelopeId: row.envelopeId,
      ...(has.balances
        ? { cash: placeInput(row.cash, row.cashInitial), bank: placeInput(row.bank, row.bankInitial) }
        : {}),
      plus: has.movement ? row.plus : '',
      transfer: has.movement ? row.transfer : '',
      withdrawals: withdrawals.map(({ item }) => ({
        place: item.place,
        kind: item.kind,
        amount: item.amount,
        purpose: item.purpose,
      })),
      ...(blank(row.note ?? '') ? {} : { note: row.note }),
    });
  }

  const released: Record<string, NoteCounts> = {};
  for (const [id, text] of Object.entries(state.released)) {
    const notes = counts(text);
    if (rowIds.includes(id) && Object.keys(notes).length > 0) {
      released[id] = notes;
    }
  }

  const form: WireForm = {
    type: state.type,
    date: state.date,
    note: state.note,
    receipts,
    rows,
    notes: { atmDenominations: [...state.atmDenominations].sort((a, b) => b - a), released, receipts: receiptNotes },
  };

  const locate = (path: string): string | null => {
    const parts = path.split('.');
    if (path === 'date' || path === 'note') {
      return path;
    }
    if (parts[0] === 'receipts' && parts.length >= 3) {
      const index = receiptIndex[Number(parts[1])];
      return index === undefined ? null : `receipt:${index}:${parts[2]}`;
    }
    if (parts[0] === 'rows' && parts.length >= 3) {
      const row = Number(parts[1]);
      const id = rowIds[row];
      if (id === undefined) {
        return null;
      }
      if (parts[2] === 'withdrawals' && parts.length >= 5) {
        const index = withdrawalIndex[row]?.[Number(parts[3])];
        return index === undefined ? null : `withdrawal:${index}:${parts[4]}`;
      }
      return `row:${id}:${parts[2]}`;
    }
    if (parts[0] === 'notes' && parts[1] === 'atmDenominations') {
      return 'atm';
    }
    return null;
  };

  return { form, locate };
}

export type Summary = { incoming: number; distributed: number; remaining: number };

/** Сколько пришло, сколько разложено и сколько осталось распределить — сразу по ходу ввода. */
export function summary(state: SheetState): Summary {
  const has = columns(state.type);
  const incoming = has.receipts ? state.receipts.reduce((sum, receipt) => sum + Math.max(0, kopecksOrZero(receipt.amount)), 0) : 0;
  const distributed = has.movement ? state.rows.reduce((sum, row) => sum + kopecksOrZero(row.plus), 0) : 0;
  return { incoming, distributed, remaining: incoming - distributed };
}

/** Подставляет суммы прошлого листа в пустые поля «плюс» и «перенос». Набранное не трогает. */
export function applyHabits(state: SheetState, habits: BudgetSummary['habits']): SheetState {
  return {
    ...state,
    rows: state.rows.map((row) => {
      const habit = habits[row.envelopeId];
      if (habit === undefined || !blank(row.plus) || !blank(row.transfer)) {
        return row;
      }
      return {
        ...row,
        plus: habit.plus === 0 ? '' : formatMoney(habit.plus),
        transfer: habit.transfer === 0 ? '' : formatMoney(habit.transfer),
      };
    }),
  };
}

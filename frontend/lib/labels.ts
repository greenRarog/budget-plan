// Русские тексты для кодов, которые присылает сервер. Сервер отвечает кодами, а не готовыми фразами.

import type { DocumentType, EnvelopeType, NoteCounts, Place, PlanAction, ReceiptKind, Violation, WithdrawalKind } from './api';
import { rubles } from './money';

export const TYPE_LABELS: Record<EnvelopeType, string> = {
  current: 'текущие расходы',
  future: 'будущие расходы',
  reserve: 'резерв',
  savings: 'накопления',
};

export const DOCUMENT_LABELS: Record<DocumentType, string> = {
  initial: 'Начальная ревизия',
  full: 'Полная раскладка',
  quick: 'Быстрое пополнение',
  revision: 'Ревизия',
};

export const PLACE_LABELS: Record<Place, string> = { cash: 'наличные', bank: 'банк' };

export const WITHDRAWAL_LABELS: Record<WithdrawalKind, string> = {
  storage: 'на хранение',
  target_expense: 'целевой расход',
};

export const RECEIPT_LABELS: Record<ReceiptKind, string> = {
  income: 'доход',
  storage_return: 'возврат из хранения',
};

/** Виды конвертов в том порядке, в каком их показывают отчёты. */
export const TYPE_ORDER: EnvelopeType[] = ['current', 'future', 'reserve', 'savings'];

const FIELD_ERRORS: Record<string, string> = {
  required: 'Заполните поле.',
  invalid: 'Неверное значение.',
  too_long: 'Слишком длинный текст.',
  too_many: 'Слишком много строк.',
  empty: 'Введите сумму.',
  format: 'Сумма записана неверно. Пример: 12 300,50',
  too_many_decimals: 'Не больше двух знаков после запятой.',
  too_large: 'Слишком большая сумма.',
  negative: 'Сумма не может быть меньше нуля.',
};

export function fieldError(code: string): string {
  return FIELD_ERRORS[code] ?? 'Неверное значение.';
}

const TREE_ERRORS: Record<string, string> = {
  bad_id: 'Неверная строка. Обновите страницу.',
  duplicate_id: 'Строка повторяется. Обновите страницу.',
  empty_name: 'Введите название.',
  name_too_long: 'Название длиннее 80 знаков.',
  duplicate_name: 'В этой группе уже есть такое название.',
  unknown_parent: 'Группа не найдена.',
  parent_not_group: 'Вложить можно только в группу.',
  cycle: 'Группу нельзя вложить в саму себя.',
  type_required: 'Выберите тип конверта.',
  type_not_allowed: 'У группы нет типа.',
  group_archived: 'Группу нельзя убрать в архив.',
  too_many_nodes: 'Слишком много строк.',
  used_envelope_removed: 'Конверт есть в зафиксированных листах: его можно убрать в архив, но не удалить.',
  kind_changed: 'Конверт нельзя превратить в группу и обратно.',
  type_changed: 'Тип конверта, который уже был в листах, изменить нельзя.',
  archived_with_balance: 'В конверте есть деньги. В архив можно убрать только пустой конверт.',
  main_not_active_envelope: 'Основным может быть только действующий конверт.',
  main_changed: 'Основной конверт закреплён после первого листа.',
};

export function treeError(code: string): string {
  return TREE_ERRORS[code] ?? 'Строка не принята.';
}

const OPERATIONS: Record<string, string> = {
  receipt: 'В начальной ревизии поступлений нет: в неё вносятся только остатки.',
  income: 'В ревизии нет доходов. Возможен только возврат из хранения.',
  movement: 'В начальной ревизии вносятся только остатки.',
  reconciliation: 'Быстрое пополнение не сверяет остатки.',
  withdrawal: 'В быстром пополнении нет изъятий.',
  decrease: 'Быстрое пополнение только добавляет деньги в конверты.',
};

/** Нарушение правил бюджета понятными словами. Название конверта подставляет вызывающий. */
export function violationText(violation: Violation, name: (id: string) => string): string {
  const where = [violation.envelopeId === null ? null : `«${name(violation.envelopeId)}»`, violation.place === null ? null : PLACE_LABELS[violation.place]]
    .filter(Boolean)
    .join(', ');
  const prefix = where === '' ? '' : where + ': ';
  const amount = violation.amount === null ? '' : rubles(Math.abs(violation.amount));
  switch (violation.code) {
    case 'date_before_previous':
      return 'Дата раньше предыдущего листа.';
    case 'date_in_future':
      return 'Дата в будущем.';
    case 'first_must_be_initial':
      return 'Первым документом должна быть начальная ревизия.';
    case 'initial_not_first':
      return 'Начальная ревизия возможна только первым документом.';
    case 'receipt_required':
      return 'Укажите хотя бы одно поступление.';
    case 'receipt_not_positive':
      return 'Сумма поступления должна быть больше нуля.';
    case 'operation_not_allowed':
      return prefix + (OPERATIONS[violation.detail ?? ''] ?? 'Действие недоступно в этом виде листа.');
    case 'unknown_envelope':
      return prefix + 'конверт не найден или убран в архив.';
    case 'duplicate_row':
      return prefix + 'конверт указан дважды.';
    case 'negative_balance_entered':
      return prefix + 'остаток не может быть меньше нуля. Долги запрещены.';
    case 'withdrawal_not_positive':
      return prefix + 'сумма изъятия должна быть больше нуля.';
    case 'withdrawal_purpose_required':
      return prefix + 'укажите назначение изъятия.';
    case 'not_fully_distributed':
      return (violation.amount ?? 0) > 0
        ? `Осталось распределить ${amount}.`
        : `Распределено на ${amount} больше, чем пришло.`;
    case 'plan_below_zero':
      return `${prefix}не хватает денег. Доступно ${amount}.`;
    case 'exact_insufficient':
      return `${prefix}на деле доступно только ${amount}.`;
    case 'cash_not_multiple_of_step':
      return prefix + 'наличные должны быть кратны 100 ₽.';
    case 'atm_not_multiple_of_step':
      return 'Сумма для банкомата не кратна 100 ₽.';
    case 'main_envelope_required':
      return 'Не выбран основной конверт. Отметьте его на странице «Конверты».';
    default:
      return prefix + 'правило бюджета нарушено.';
  }
}

const NOTE_ISSUES: Record<string, string> = {
  released_notes_assumed: 'купюры, которые вынимаются, не названы: принят набор от крупных к мелким.',
  released_notes_mismatch: 'названные купюры не дают нужной суммы: принят набор от крупных к мелким.',
  receipt_notes_assumed: 'купюры наличного поступления не названы: принят набор от крупных к мелким.',
  receipt_notes_mismatch: 'названные купюры поступления не дают его суммы: принят набор от крупных к мелким.',
  exchange_needed: 'Банкомат не выдаёт нужные купюры: часть суммы придётся разменять.',
  atm_amount_unavailable: 'Сумму снятия не набрать купюрами, которые выдаёт банкомат.',
  small_change: 'В листе есть суммы не кратные 100 ₽: мелочь перекладывается вручную.',
};

export function noteIssueText(
  issue: { code: string; envelopeId: string | null; receiptIndex: number | null },
  name: (id: string) => string,
): string {
  const text = NOTE_ISSUES[issue.code] ?? 'Проверьте купюры.';
  if (issue.envelopeId !== null) {
    return `«${name(issue.envelopeId)}»: ${text}`;
  }
  if (issue.receiptIndex !== null) {
    return `Поступление ${issue.receiptIndex + 1}: ${text}`;
  }
  return text;
}

/** Купюры словами: «5 000 × 2, 500 × 1». Пустой набор — пустая строка. */
export function notesText(notes: NoteCounts | null): string {
  if (notes === null) {
    return '';
  }
  return Object.entries(notes)
    .filter(([, count]) => count > 0)
    .sort(([a], [b]) => Number(b) - Number(a))
    .map(([value, count]) => `${Number(value).toLocaleString('ru-RU')} × ${count}`)
    .join(', ');
}

/**
 * Шаги, которые попадают в «Что сделать руками»: банкомат, размен, изъятия и остаток основного счёта.
 * Что положить в конверты и перевести на счета, видно из таблицы листа, и в список не выносится.
 */
export const LISTED_STEPS: readonly string[] = [
  'deposit_cash',
  'withdraw_cash',
  'exchange_notes',
  'withdrawal_from_cash',
  'withdrawal_from_bank',
  'leave_on_main',
];

export const NOTHING_BY_HAND = 'Руками делать ничего не нужно.';

export const NO_ATM = 'В банкомат идти не нужно.';

/** Шаги для «Что сделать руками», в порядке выполнения. */
export function listedSteps(actions: PlanAction[]): PlanAction[] {
  return actions.filter((action) => LISTED_STEPS.includes(action.kind));
}

/** Что написать, когда список пуст. Если остались только раскладка и переводы, руками делать есть что, но всё это видно из таблицы. */
export function noStepsText(actions: PlanAction[]): string {
  return actions.length === 0 ? NOTHING_BY_HAND : NO_ATM;
}

/** Шаг списка действий: что сделать руками. Сумма по плану, а если на деле она другая — обе. */
export function actionText(action: PlanAction, name: (id: string) => string): string {
  const envelope = action.envelopeId === null ? '' : `«${name(action.envelopeId)}»`;
  const sum = action.actual === action.plan ? rubles(action.plan) : `${rubles(action.plan)} (на деле ${rubles(action.actual)})`;
  const notes = notesText(action.notes);
  const withNotes = notes === '' ? '' : ` — купюры: ${notes}`;
  const purpose = action.purpose
    ? ` — ${action.purpose}${action.withdrawalKind ? ` (${WITHDRAWAL_LABELS[action.withdrawalKind]})` : ''}`
    : '';
  switch (action.kind) {
    case 'deposit_cash':
      return `Внести наличные на основной счёт: ${sum}${withNotes}`;
    case 'withdraw_cash':
      return `Снять в банкомате ${sum}${withNotes}`;
    case 'exchange_notes': {
      const receive = notesText(action.newNotes);
      return `Разменять ${sum}${notes === '' ? '' : `: отдать ${notes}`}${receive === '' ? '' : `, получить ${receive}`}`;
    }
    case 'withdrawal_from_cash':
      return `Вынуть из конверта ${envelope} ${sum}${purpose}${withNotes}`;
    case 'withdrawal_from_bank':
      return `Вывести со счёта ${envelope} ${sum}${purpose}`;
    case 'leave_on_main':
      return `На основном счёте должно остаться ${sum}`;
    default:
      return `${envelope} ${sum}`.trim();
  }
}

/** Дата «22.12.2026» из записи «2026-12-22». */
export function dateText(iso: string): string {
  const [year, month, day] = iso.split('-');
  return `${day}.${month}.${year}`;
}

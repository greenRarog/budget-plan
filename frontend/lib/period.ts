// Периоды отчётов: месяц, квартал, год и всё время. Произвольного периода нет (R10).
// Даты считаются целыми числами, без часовых поясов: сутки бюджета задаёт сервер.

import type { PeriodKind } from './api';

export type PeriodRef =
  | { kind: 'month'; year: number; index: number }
  | { kind: 'quarter'; year: number; index: number }
  | { kind: 'year'; year: number }
  | { kind: 'all' };

export const PERIOD_KINDS: { kind: PeriodKind; title: string }[] = [
  { kind: 'month', title: 'Месяц' },
  { kind: 'quarter', title: 'Квартал' },
  { kind: 'year', title: 'Год' },
  { kind: 'all', title: 'Всё время' },
];

const MONTHS = [
  'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
  'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь',
];
const MONTHS_GENITIVE = [
  'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
  'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря',
];

const MIN_YEAR = 2000;
const MAX_YEAR = 2100;

function parts(iso: string): { year: number; month: number; day: number } {
  const [year, month, day] = iso.split('-').map(Number);
  return { year, month, day };
}

function iso(year: number, month: number, day: number): string {
  return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

function daysIn(year: number, month: number): number {
  return new Date(Date.UTC(year, month, 0)).getUTCDate();
}

/** Период нужного вида, в который попадает дата. */
export function periodContaining(kind: PeriodKind, date: string): PeriodRef {
  const { year, month } = parts(date);
  switch (kind) {
    case 'month':
      return { kind, year, index: month };
    case 'quarter':
      return { kind, year, index: Math.ceil(month / 3) };
    case 'year':
      return { kind, year };
    default:
      return { kind: 'all' };
  }
}

/** Первый и последний день периода. У «всего времени» границ нет. */
export function periodBounds(ref: PeriodRef): { from: string; to: string } | null {
  switch (ref.kind) {
    case 'month':
      return { from: iso(ref.year, ref.index, 1), to: iso(ref.year, ref.index, daysIn(ref.year, ref.index)) };
    case 'quarter': {
      const last = ref.index * 3;
      return { from: iso(ref.year, last - 2, 1), to: iso(ref.year, last, daysIn(ref.year, last)) };
    }
    case 'year':
      return { from: iso(ref.year, 1, 1), to: iso(ref.year, 12, 31) };
    default:
      return null;
  }
}

/** Соседний период того же вида: −1 — предыдущий, +1 — следующий. */
export function shiftPeriod(ref: PeriodRef, delta: 1 | -1): PeriodRef {
  switch (ref.kind) {
    case 'month':
    case 'quarter': {
      const size = ref.kind === 'month' ? 12 : 4;
      const position = ref.year * size + (ref.index - 1) + delta;
      return { kind: ref.kind, year: Math.floor(position / size), index: (position % size) + 1 };
    }
    case 'year':
      return { kind: 'year', year: ref.year + delta };
    default:
      return ref;
  }
}

/**
 * Тот же участок времени, но другим видом периода. Если сегодняшний день внутри
 * открытого периода, новый период берётся по нему, иначе по началу открытого.
 */
export function switchKind(ref: PeriodRef, kind: PeriodKind, today: string): PeriodRef {
  const bounds = periodBounds(ref);
  const anchor = bounds === null || (bounds.from <= today && today <= bounds.to) ? today : bounds.from;
  return periodContaining(kind, anchor);
}

export function periodTitle(ref: PeriodRef): string {
  switch (ref.kind) {
    case 'month':
      return `${MONTHS[ref.index - 1]} ${ref.year}`;
    case 'quarter':
      return `${ref.index} квартал ${ref.year}`;
    case 'year':
      return `${ref.year} год`;
    default:
      return 'Всё время';
  }
}

export function periodQuery(ref: PeriodRef): string {
  switch (ref.kind) {
    case 'month':
    case 'quarter':
      return `kind=${ref.kind}&year=${ref.year}&index=${ref.index}`;
    case 'year':
      return `kind=year&year=${ref.year}`;
    default:
      return 'kind=all';
  }
}

function wholeNumber(text: string | null, min: number, max: number): number | null {
  if (text === null || !/^\d{1,4}$/.test(text)) {
    return null;
  }
  const value = Number(text);
  return value >= min && value <= max ? value : null;
}

/** Период из адреса страницы. Чего-то не хватает или записано неверно — текущий месяц. */
export function readPeriod(params: { get(name: string): string | null }, today: string): PeriodRef {
  const fallback = periodContaining('month', today);
  const kind = params.get('kind');
  if (kind === 'all') {
    return { kind };
  }
  const year = wholeNumber(params.get('year'), MIN_YEAR, MAX_YEAR);
  if (year === null) {
    return fallback;
  }
  if (kind === 'year') {
    return { kind, year };
  }
  if (kind === 'month' || kind === 'quarter') {
    const index = wholeNumber(params.get('index'), 1, kind === 'month' ? 12 : 4);
    return index === null ? fallback : { kind, year, index };
  }
  return fallback;
}

/** Есть ли смысл листать назад: начало периода позже первого листа. */
export function hasEarlier(ref: PeriodRef, firstDocumentDate: string | null): boolean {
  const bounds = periodBounds(ref);
  // Раньше первого года, который принимает сервер, листать нельзя, даже если лист датирован раньше.
  return bounds !== null && firstDocumentDate !== null && bounds.from > firstDocumentDate && bounds.from > iso(MIN_YEAR, 1, 1);
}

/** Есть ли смысл листать вперёд: период закончился раньше сегодняшнего дня. */
export function hasLater(ref: PeriodRef, today: string): boolean {
  const bounds = periodBounds(ref);
  return bounds !== null && bounds.to < today;
}

/** «5 мая» или, с годом, «5 мая 2027». */
export function dayText(date: string, withYear = false): string {
  const { year, month, day } = parts(date);
  return `${day} ${MONTHS_GENITIVE[month - 1]}${withYear ? ` ${year}` : ''}`;
}

/** Отрезок между сверками: «10 апреля – 5 мая 2027». Годы пишутся оба, если они разные. */
export function stretchText(from: string, to: string): string {
  const sameYear = parts(from).year === parts(to).year;
  return `${dayText(from, !sameYear)}\u00a0–\u00a0${dayText(to, true)}`;
}

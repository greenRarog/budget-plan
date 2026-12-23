// Разбор и запись сумм. Правила те же, что на сервере (общая таблица примеров: spec/money-input.json).
// Окончательно сумму разбирает сервер: браузер нужен только для подсказок по ходу ввода.

export type MoneyError = 'empty' | 'format' | 'too_many_decimals' | 'too_large' | 'negative';
export type ParsedMoney = { ok: true; kopecks: number } | { ok: false; error: MoneyError };

const SPACES = /[\t\n\v\f\r\u0085\p{Z}]+/gu;
const SHAPE = /^([+\-\u2212]?)([0-9]+)(?:[.,]([0-9]+))?$/;
const MAX_INTEGER_DIGITS = 10;

export function parseMoney(input: string, allowNegative = true): ParsedMoney {
  const compact = input.replace(SPACES, '');
  if (compact === '') {
    return { ok: false, error: 'empty' };
  }
  const parts = SHAPE.exec(compact);
  if (parts === null) {
    return { ok: false, error: 'format' };
  }
  const fraction = parts[3] ?? '';
  if (fraction.length > 2) {
    return { ok: false, error: 'too_many_decimals' };
  }
  const integer = parts[2].replace(/^0+/, '');
  if (integer.length > MAX_INTEGER_DIGITS) {
    return { ok: false, error: 'too_large' };
  }
  const absolute = Number(integer === '' ? '0' : integer) * 100 + Number(fraction.padEnd(2, '0'));
  const negative = (parts[1] === '-' || parts[1] === '\u2212') && absolute !== 0;
  if (negative && !allowNegative) {
    return { ok: false, error: 'negative' };
  }
  return { ok: true, kopecks: negative ? -absolute : absolute };
}

/** Сумма в копейках для расчёта подсказки; пустое или неверное поле считается нулём. */
export function kopecksOrZero(input: string): number {
  const parsed = parseMoney(input);
  return parsed.ok ? parsed.kopecks : 0;
}

/** Запись суммы для показа: тройки цифр через неразрывный пробел, копейки только когда они есть. */
export function formatMoney(kopecks: number): string {
  const absolute = Math.abs(kopecks);
  const rubles = Math.floor(absolute / 100);
  const rest = absolute % 100;
  const grouped = String(rubles).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
  const text = rest === 0 ? grouped : `${grouped},${String(rest).padStart(2, '0')}`;
  return kopecks < 0 ? '\u2212' + text : text;
}

export function rubles(kopecks: number): string {
  return formatMoney(kopecks) + '\u00a0₽';
}

/** Сумма со знаком для строк баланса: «+65 000 ₽», «−4 000 ₽». */
export function signed(kopecks: number): string {
  return (kopecks > 0 ? '+' : '') + rubles(kopecks);
}

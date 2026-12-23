// Геометрия простых графиков отчётов. Чистые функции: рисование — в компонентах.

/** Ближайшее сверху «круглое» число (1; 1,2; 1,5; 2; 2,5; 3; 4; 5; 6; 8 × 10ⁿ): верх шкалы графика. */
export function niceCeiling(value: number): number {
  if (value <= 0) {
    return 1;
  }
  const power = 10 ** Math.floor(Math.log10(value));
  for (const step of [1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10]) {
    // Округление убирает хвосты двоичной дроби вроде 1,2 × 10 000 = 12 000,000000000002.
    const top = Math.round(step * power * 1000) / 1000;
    if (top >= value) {
      return top;
    }
  }
  return 10 * power;
}

/** Доля от верха шкалы в процентах, от 0 до 100. Ниже нуля не опускается. */
export function share(value: number, top: number): number {
  if (top <= 0 || value <= 0) {
    return 0;
  }
  return Math.min(100, (value / top) * 100);
}

/** Короткая запись рублей для делений шкалы: «9 500», «50 тыс.», «1,2 млн». */
export function compactRubles(kopecks: number): string {
  const rubles = Math.round(kopecks / 100);
  const short = (value: number, unit: string) =>
    `${(Math.round(value * 10) / 10).toString().replace('.', ',')}\u00a0${unit}`;
  if (Math.abs(rubles) >= 1_000_000) {
    return short(rubles / 1_000_000, 'млн');
  }
  if (Math.abs(rubles) >= 10_000) {
    return short(rubles / 1_000, 'тыс.');
  }
  return String(rubles).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
}

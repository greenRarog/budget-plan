import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { formatMoney, kopecksOrZero, parseMoney, rubles } from './money';

type Case = { input: string; kopecks?: number; error?: string };
// Та же таблица примеров, по которой проверяется разбор сумм на сервере.
const spec = JSON.parse(readFileSync(new URL('../../spec/money-input.json', import.meta.url), 'utf8')) as {
  cases: Case[];
  nonNegativeCases: Case[];
};

describe('разбор суммы совпадает с сервером', () => {
  it('таблица примеров не пуста', () => {
    expect(spec.cases.length).toBeGreaterThan(40);
    expect(spec.nonNegativeCases.length).toBeGreaterThan(2);
  });

  for (const [group, allowNegative] of [['cases', true], ['nonNegativeCases', false]] as const) {
    spec[group].forEach((example, index) => {
      it(`${group} #${index} ${JSON.stringify(example.input)}`, () => {
        const parsed = parseMoney(example.input, allowNegative);
        if (example.error !== undefined) {
          expect(parsed).toEqual({ ok: false, error: example.error });
        } else {
          expect(parsed).toEqual({ ok: true, kopecks: example.kopecks });
          expect(Object.is(parsed.ok ? parsed.kopecks : null, -0)).toBe(false);
        }
      });
    });
  }
});

describe('запись суммы', () => {
  it('группирует тройки неразрывным пробелом и показывает копейки только когда они есть', () => {
    expect(formatMoney(0)).toBe('0');
    expect(formatMoney(50_000)).toBe('500');
    expect(formatMoney(1_230_000)).toBe('12\u00a0300');
    expect(formatMoney(1_230_050)).toBe('12\u00a0300,50');
    expect(formatMoney(100_000_001)).toBe('1\u00a0000\u00a0000,01');
    expect(formatMoney(-500_000)).toBe('\u22125\u00a0000');
    expect(formatMoney(-5)).toBe('\u22120,05');
    expect(rubles(350_000)).toBe('3\u00a0500\u00a0₽');
  });

  it('записанная сумма читается обратно без потерь', () => {
    for (const kopecks of [0, 1, 99, 100, 123_456_789, -1, -50_000, 999_999_999_999]) {
      expect(parseMoney(formatMoney(kopecks))).toEqual({ ok: true, kopecks });
    }
  });

  it('пустое и неверное поле в подсказке считается нулём', () => {
    expect(kopecksOrZero('')).toBe(0);
    expect(kopecksOrZero('12,')).toBe(0);
    expect(kopecksOrZero('1 500')).toBe(150_000);
  });
});

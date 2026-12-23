import { describe, expect, it } from 'vitest';
import { compactRubles, niceCeiling, share } from './chart';

describe('геометрия графика', () => {
  it('подбирает круглый верх шкалы', () => {
    expect(niceCeiling(0)).toBe(1);
    expect(niceCeiling(-5)).toBe(1);
    expect(niceCeiling(1)).toBe(1);
    expect(niceCeiling(3)).toBe(3);
    expect(niceCeiling(5.1)).toBe(6);
    expect(niceCeiling(9)).toBe(10);
    expect(niceCeiling(11_000)).toBe(12_000);
    expect(niceCeiling(18_000)).toBe(20_000);
    expect(niceCeiling(20_000)).toBe(20_000);
    expect(niceCeiling(20_001)).toBe(25_000);
    expect(niceCeiling(35_000)).toBe(40_000);
    expect(niceCeiling(52_000)).toBe(60_000);
    expect(niceCeiling(81_000)).toBe(100_000);
    expect(niceCeiling(5_200_000)).toBe(6_000_000);
  });

  it('верх шкалы не ниже значения и не выше него больше чем на четверть с небольшим', () => {
    for (const value of [1, 7, 99, 100, 101, 1_201, 4_999, 123_456, 9_999_999]) {
      expect(niceCeiling(value)).toBeGreaterThanOrEqual(value);
      expect(niceCeiling(value)).toBeLessThanOrEqual(value * 1.34);
      // Половина шкалы — тоже целое число: деление подписывается без дробей.
      expect(Number.isInteger(niceCeiling(value * 100) / 2)).toBe(true);
    }
  });

  it('считает долю столбца', () => {
    expect(share(50, 100)).toBe(50);
    expect(share(100, 100)).toBe(100);
    expect(share(150, 100)).toBe(100);
    expect(share(0, 100)).toBe(0);
    expect(share(-10, 100)).toBe(0);
    expect(share(10, 0)).toBe(0);
  });

  it('коротко пишет деления шкалы', () => {
    expect(compactRubles(0)).toBe('0');
    expect(compactRubles(950_000)).toBe('9\u00a0500');
    expect(compactRubles(999_900)).toBe('9\u00a0999');
    expect(compactRubles(1_000_000)).toBe('10\u00a0тыс.');
    expect(compactRubles(5_250_000)).toBe('52,5\u00a0тыс.');
    expect(compactRubles(10_000_000)).toBe('100\u00a0тыс.');
    expect(compactRubles(120_000_000)).toBe('1,2\u00a0млн');
    expect(compactRubles(100_000_000)).toBe('1\u00a0млн');
  });
});

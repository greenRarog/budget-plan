import { describe, expect, it } from 'vitest';
import {
  dayText,
  hasEarlier,
  hasLater,
  periodBounds,
  periodContaining,
  periodQuery,
  periodTitle,
  readPeriod,
  shiftPeriod,
  stretchText,
  switchKind,
  type PeriodRef,
} from './period';

const params = (query: string) => new URLSearchParams(query);
const TODAY = '2027-06-15';

describe('период отчёта', () => {
  it('находит период по дате', () => {
    expect(periodContaining('month', '2027-04-10')).toEqual({ kind: 'month', year: 2027, index: 4 });
    expect(periodContaining('quarter', '2027-03-31')).toEqual({ kind: 'quarter', year: 2027, index: 1 });
    expect(periodContaining('quarter', '2027-04-01')).toEqual({ kind: 'quarter', year: 2027, index: 2 });
    expect(periodContaining('quarter', '2027-12-31')).toEqual({ kind: 'quarter', year: 2027, index: 4 });
    expect(periodContaining('year', '2027-12-31')).toEqual({ kind: 'year', year: 2027 });
    expect(periodContaining('all', '2027-12-31')).toEqual({ kind: 'all' });
  });

  it('знает границы, включая високосный февраль', () => {
    expect(periodBounds({ kind: 'month', year: 2027, index: 4 })).toEqual({ from: '2027-04-01', to: '2027-04-30' });
    expect(periodBounds({ kind: 'month', year: 2028, index: 2 })).toEqual({ from: '2028-02-01', to: '2028-02-29' });
    expect(periodBounds({ kind: 'month', year: 2027, index: 2 })).toEqual({ from: '2027-02-01', to: '2027-02-28' });
    expect(periodBounds({ kind: 'month', year: 2027, index: 12 })).toEqual({ from: '2027-12-01', to: '2027-12-31' });
    expect(periodBounds({ kind: 'quarter', year: 2027, index: 2 })).toEqual({ from: '2027-04-01', to: '2027-06-30' });
    expect(periodBounds({ kind: 'quarter', year: 2027, index: 4 })).toEqual({ from: '2027-10-01', to: '2027-12-31' });
    expect(periodBounds({ kind: 'year', year: 2027 })).toEqual({ from: '2027-01-01', to: '2027-12-31' });
    expect(periodBounds({ kind: 'all' })).toBeNull();
  });

  it('листает через границу года', () => {
    expect(shiftPeriod({ kind: 'month', year: 2027, index: 1 }, -1)).toEqual({ kind: 'month', year: 2026, index: 12 });
    expect(shiftPeriod({ kind: 'month', year: 2026, index: 12 }, 1)).toEqual({ kind: 'month', year: 2027, index: 1 });
    expect(shiftPeriod({ kind: 'month', year: 2027, index: 4 }, 1)).toEqual({ kind: 'month', year: 2027, index: 5 });
    expect(shiftPeriod({ kind: 'quarter', year: 2027, index: 1 }, -1)).toEqual({ kind: 'quarter', year: 2026, index: 4 });
    expect(shiftPeriod({ kind: 'quarter', year: 2027, index: 4 }, 1)).toEqual({ kind: 'quarter', year: 2028, index: 1 });
    expect(shiftPeriod({ kind: 'year', year: 2027 }, -1)).toEqual({ kind: 'year', year: 2026 });
    expect(shiftPeriod({ kind: 'all' }, 1)).toEqual({ kind: 'all' });
  });

  it('туда и обратно возвращает тот же период', () => {
    const periods: PeriodRef[] = [
      { kind: 'month', year: 2027, index: 1 },
      { kind: 'month', year: 2027, index: 12 },
      { kind: 'quarter', year: 2027, index: 1 },
      { kind: 'quarter', year: 2027, index: 4 },
      { kind: 'year', year: 2027 },
    ];
    for (const period of periods) {
      expect(shiftPeriod(shiftPeriod(period, 1), -1)).toEqual(period);
      expect(shiftPeriod(shiftPeriod(period, -1), 1)).toEqual(period);
      // Соседние периоды идут встык, без пропусков и наложений.
      const next = periodBounds(shiftPeriod(period, 1));
      const own = periodBounds(period);
      expect(next !== null && own !== null && next.from > own.to).toBe(true);
    }
  });

  it('пишет название', () => {
    expect(periodTitle({ kind: 'month', year: 2027, index: 4 })).toBe('Апрель 2027');
    expect(periodTitle({ kind: 'quarter', year: 2027, index: 2 })).toBe('2 квартал 2027');
    expect(periodTitle({ kind: 'year', year: 2027 })).toBe('2027 год');
    expect(periodTitle({ kind: 'all' })).toBe('Всё время');
  });

  it('составляет запрос к серверу', () => {
    expect(periodQuery({ kind: 'month', year: 2027, index: 4 })).toBe('kind=month&year=2027&index=4');
    expect(periodQuery({ kind: 'quarter', year: 2027, index: 2 })).toBe('kind=quarter&year=2027&index=2');
    expect(periodQuery({ kind: 'year', year: 2027 })).toBe('kind=year&year=2027');
    expect(periodQuery({ kind: 'all' })).toBe('kind=all');
  });

  it('читает период из адреса и возвращает его же из запроса', () => {
    const periods: PeriodRef[] = [
      { kind: 'month', year: 2027, index: 4 },
      { kind: 'quarter', year: 2026, index: 4 },
      { kind: 'year', year: 2026 },
      { kind: 'all' },
    ];
    for (const period of periods) {
      expect(readPeriod(params(periodQuery(period)), TODAY)).toEqual(period);
    }
  });

  it('при неверном адресе показывает текущий месяц', () => {
    const current = { kind: 'month', year: 2027, index: 6 };
    for (const query of [
      '',
      'kind=week&year=2027&index=1',
      'kind=month&year=2027',
      'kind=month&year=2027&index=13',
      'kind=month&year=2027&index=0',
      'kind=quarter&year=2027&index=5',
      'kind=year',
      'kind=year&year=1999',
      'kind=year&year=2101',
      'kind=month&year=abc&index=1',
      'kind=month&year=2027&index=1.5',
      'kind=month&year=2027&index=-1',
      'kind=month&year=20270&index=1',
      'year=2027&index=4',
    ]) {
      expect(readPeriod(params(query), TODAY), query).toEqual(current);
    }
  });

  it('меняет вид периода, оставаясь на том же времени', () => {
    // Сегодня внутри открытого периода — берётся сегодняшний день.
    expect(switchKind({ kind: 'quarter', year: 2027, index: 2 }, 'month', TODAY)).toEqual({ kind: 'month', year: 2027, index: 6 });
    expect(switchKind({ kind: 'all' }, 'month', TODAY)).toEqual({ kind: 'month', year: 2027, index: 6 });
    expect(switchKind({ kind: 'year', year: 2027 }, 'quarter', TODAY)).toEqual({ kind: 'quarter', year: 2027, index: 2 });
    // Открыт прошлый период — берётся его начало.
    expect(switchKind({ kind: 'quarter', year: 2027, index: 1 }, 'month', TODAY)).toEqual({ kind: 'month', year: 2027, index: 1 });
    expect(switchKind({ kind: 'month', year: 2026, index: 11 }, 'quarter', TODAY)).toEqual({ kind: 'quarter', year: 2026, index: 4 });
    expect(switchKind({ kind: 'month', year: 2026, index: 11 }, 'year', TODAY)).toEqual({ kind: 'year', year: 2026 });
    expect(switchKind({ kind: 'month', year: 2026, index: 11 }, 'all', TODAY)).toEqual({ kind: 'all' });
  });

  it('не листает раньше первого листа и позже сегодняшнего дня', () => {
    const april: PeriodRef = { kind: 'month', year: 2027, index: 4 };
    const june: PeriodRef = { kind: 'month', year: 2027, index: 6 };
    // Первый лист 1 апреля: раньше апреля смотреть нечего.
    expect(hasEarlier(april, '2027-04-01')).toBe(false);
    expect(hasEarlier(april, '2027-03-31')).toBe(true);
    expect(hasEarlier(june, '2027-04-01')).toBe(true);
    expect(hasEarlier(june, null)).toBe(false);
    expect(hasEarlier({ kind: 'all' }, '2027-04-01')).toBe(false);
    // Сервер не принимает годы раньше 2000-го.
    expect(hasEarlier({ kind: 'year', year: 2000 }, '1995-01-01')).toBe(false);
    expect(hasEarlier({ kind: 'year', year: 2001 }, '1995-01-01')).toBe(true);
    // Июнь — текущий месяц: дальше листать некуда.
    expect(hasLater(june, TODAY)).toBe(false);
    expect(hasLater(april, TODAY)).toBe(true);
    expect(hasLater({ kind: 'month', year: 2027, index: 5 }, '2027-05-31')).toBe(false);
    expect(hasLater({ kind: 'month', year: 2027, index: 5 }, '2027-06-01')).toBe(true);
    expect(hasLater({ kind: 'year', year: 2027 }, TODAY)).toBe(false);
    expect(hasLater({ kind: 'all' }, TODAY)).toBe(false);
  });

  it('пишет даты и отрезки словами', () => {
    expect(dayText('2027-05-05')).toBe('5 мая');
    expect(dayText('2027-05-05', true)).toBe('5 мая 2027');
    expect(stretchText('2027-04-10', '2027-05-05')).toBe('10 апреля\u00a0–\u00a05 мая 2027');
    expect(stretchText('2026-12-20', '2027-01-10')).toBe('20 декабря 2026\u00a0–\u00a010 января 2027');
  });
});

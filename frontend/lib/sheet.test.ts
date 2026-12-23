import { describe, expect, it } from 'vitest';
import type { BudgetNode, BudgetSummary, ComputedPlace, StoredDocument } from './api';
import { applyHabits, canAnnotate, columns, newSheet, rebase, sheetFromStored, summary, toWire, type SheetState } from './sheet';

// Все названия и суммы вымышлены.
function node(id: string, extra: Partial<BudgetNode> = {}): BudgetNode {
  return {
    id,
    kind: 'envelope',
    name: id,
    parentId: null,
    type: 'current',
    archived: false,
    depth: 0,
    used: true,
    totals: { cashPlan: 0, cashExact: 0, bankPlan: 0, bankExact: 0 },
    cashReconciledOn: null,
    bankReconciledOn: null,
    ...extra,
  };
}

function budget(tree: BudgetNode[]): BudgetSummary {
  return {
    stateVersion: 3,
    settings: { timezone: 'Europe/Moscow', atmDenominations: [5000, 1000] },
    today: '2026-12-22',
    tree,
    mainEnvelopeId: 'main',
    total: { cashPlan: 0, cashExact: 0, bankPlan: 0, bankExact: 0 },
    documents: { count: 1, lastDate: '2026-12-01' },
    habits: {},
    sources: [],
    purposes: [],
  };
}

const family = budget([
  node('main', { totals: { cashPlan: 0, cashExact: 0, bankPlan: 400_000, bankExact: 380_000 } }),
  node('home', { kind: 'group', type: null }),
  node('goal', { parentId: 'home', depth: 1, type: 'future' }),
  node('a', { parentId: 'home', depth: 1, totals: { cashPlan: 300_000, cashExact: 300_000, bankPlan: 0, bankExact: 0 } }),
  node('old', { archived: true }),
  node('b', { type: 'reserve' }),
]);

function c1(lastPlus = '4000'): SheetState {
  const sheet = newSheet(family, 'full');
  sheet.receipts = [
    { source: 'Работа', amount: '30 000', place: 'bank', kind: 'income', alreadyCredited: true, notes: {} },
    { source: 'Подработка', amount: '5 000', place: 'cash', kind: 'income', alreadyCredited: true, notes: {} },
  ];
  const plus: Record<string, [string, string]> = { main: ['20000', '20000'], goal: ['5000', '5000'], a: ['6000', ''], b: [lastPlus, ''] };
  sheet.rows = sheet.rows.map((row) => ({ ...row, plus: plus[row.envelopeId][0], transfer: plus[row.envelopeId][1] }));
  return sheet;
}

describe('новый лист', () => {
  it('берёт действующие конверты в порядке дерева и подставляет остатки из учёта', () => {
    const sheet = newSheet(family, 'full');

    expect(sheet.rows.map((row) => row.envelopeId)).toEqual(['main', 'goal', 'a', 'b']);
    expect(sheet.rows[0]).toMatchObject({ cash: '0', bank: '4\u00a0000', bankInitial: '4\u00a0000', plus: '', transfer: '' });
    expect(sheet.rows[2].cash).toBe('3\u00a0000');
    expect(sheet.date).toBe('2026-12-22');
    expect(sheet.atmDenominations).toEqual([5000, 1000]);
    expect(sheet.receipts).toHaveLength(1);
    expect(newSheet(family, 'revision').receipts).toEqual([]);
    expect(newSheet(family, 'initial').receipts).toEqual([]);
  });

  it('у каждого вида листа свои части', () => {
    expect(columns('full')).toEqual({ balances: true, movement: true, receipts: true, withdrawals: true });
    expect(columns('quick')).toEqual({ balances: false, movement: true, receipts: true, withdrawals: false });
    expect(columns('revision')).toEqual({ balances: true, movement: true, receipts: true, withdrawals: true });
    expect(columns('initial')).toEqual({ balances: true, movement: false, receipts: false, withdrawals: false });
  });
});

describe('форма для сервера', () => {
  it('нетронутый остаток подтверждается, изменённый вводится заново, стёртый не сверяется', () => {
    const sheet = newSheet(family, 'full');
    sheet.rows[0].bank = '53 800';
    sheet.rows[2].cash = '';
    sheet.rows[3].cash = '0';

    const { form } = toWire(sheet);

    expect(form.rows[0].bank).toEqual({ status: 'entered', amount: '53 800' });
    expect(form.rows[0].cash).toEqual({ status: 'confirmed' });
    expect(form.rows[2].cash).toEqual({ status: 'skipped' });
    // Набрано то же, что стояло: остаток подтверждён.
    expect(form.rows[3].cash).toEqual({ status: 'confirmed' });
    // Пустая строка поступления не отправляется.
    expect(form.receipts).toEqual([]);
    expect(form.notes).toEqual({ atmDenominations: [5000, 1000], released: {}, receipts: {} });
  });

  it('C1: суммы уходят как набраны, остаток к распределению считается сразу', () => {
    const { form } = toWire(c1());

    expect(form.type).toBe('full');
    expect(form.receipts.map((receipt) => receipt.amount)).toEqual(['30 000', '5 000']);
    expect(form.rows.map((row) => [row.envelopeId, row.plus, row.transfer])).toEqual([
      ['main', '20000', '20000'],
      ['goal', '5000', '5000'],
      ['a', '6000', ''],
      ['b', '4000', ''],
    ]);
    expect(summary(c1())).toEqual({ incoming: 3_500_000, distributed: 3_500_000, remaining: 0 });
    expect(summary(c1('3500')).remaining).toBe(50_000);
    expect(summary(c1('4500')).remaining).toBe(-50_000);
    // Недописанная сумма в подсказке считается нулём, а не ломает её.
    expect(summary(c1('4 5,')).remaining).toBe(400_000);
  });

  it('быстрое пополнение отправляет только выбранные конверты и не сверяет остатки', () => {
    const sheet = newSheet(family, 'quick');
    sheet.receipts[0] = { ...sheet.receipts[0], source: 'Подработка', amount: '1000', place: 'cash' };
    sheet.rows[2].plus = '1000';

    const { form, locate } = toWire(sheet);

    expect(form.rows).toEqual([{ envelopeId: 'a', plus: '1000', transfer: '', withdrawals: [] }]);
    expect(locate('rows.0.plus')).toBe('row:a:plus');
    expect(locate('rows.1.plus')).toBeNull();
  });

  it('начальная ревизия вносит только остатки', () => {
    const sheet = newSheet(family, 'initial');
    sheet.rows[1].plus = '500';
    sheet.rows[1].cash = '2 500';
    sheet.receipts = [{ source: 'Работа', amount: '1', place: 'bank', kind: 'income', alreadyCredited: true, notes: {} }];

    const { form } = toWire(sheet);

    expect(form.receipts).toEqual([]);
    expect(form.rows).toHaveLength(4);
    expect(form.rows[1]).toMatchObject({ plus: '', transfer: '', cash: { status: 'entered', amount: '2 500' } });
    expect(summary(sheet)).toEqual({ incoming: 0, distributed: 0, remaining: 0 });
  });

  it('изъятия попадают в строку своего конверта, купюры — к своему поступлению', () => {
    const sheet = c1();
    sheet.receipts.unshift({ source: '', amount: ' ', place: 'bank', kind: 'income', alreadyCredited: true, notes: {} });
    sheet.receipts[2].notes = { '5000': '1', '1000': '', '500': 'x' };
    sheet.receipts[1].notes = { '5000': '6' };
    sheet.withdrawals = [
      { envelopeId: 'b', place: 'cash', kind: 'storage', amount: '', purpose: '' },
      { envelopeId: 'a', place: 'cash', kind: 'storage', amount: '1000', purpose: 'Сейф' },
      { envelopeId: 'a', place: 'bank', kind: 'target_expense', amount: '500', purpose: 'Подарок' },
    ];
    sheet.released = { a: { '1000': '1' }, gone: { '500': '2' }, b: { '500': '0' } };

    const { form, locate } = toWire(sheet);

    expect(form.receipts).toHaveLength(2);
    // Купюры банковского поступления не имеют смысла и не отправляются.
    expect(form.notes.receipts).toEqual({ '1': { '5000': 1 } });
    expect(form.notes.released).toEqual({ a: { '1000': 1 } });
    expect(form.rows[2].withdrawals).toEqual([
      { place: 'cash', kind: 'storage', amount: '1000', purpose: 'Сейф' },
      { place: 'bank', kind: 'target_expense', amount: '500', purpose: 'Подарок' },
    ]);
    expect(form.rows[3].withdrawals).toEqual([]);
    // Адрес ошибки из ответа сервера указывает на поле на экране.
    expect(locate('receipts.0.amount')).toBe('receipt:1:amount');
    expect(locate('receipts.1.source')).toBe('receipt:2:source');
    expect(locate('rows.2.withdrawals.1.purpose')).toBe('withdrawal:2:purpose');
    expect(locate('rows.0.cash.amount')).toBe('row:main:cash');
    expect(locate('rows.3.transfer')).toBe('row:b:transfer');
    expect(locate('date')).toBe('date');
    expect(locate('notes.atmDenominations')).toBe('atm');
    expect(locate('rows.9.plus')).toBeNull();
    expect(locate('type')).toBeNull();
  });

  it('отметка «уже на карте» относится только к банку', () => {
    const sheet = c1();
    sheet.receipts[0].alreadyCredited = false;
    sheet.receipts[1].alreadyCredited = false;

    const { form } = toWire(sheet);

    expect(form.receipts[0].alreadyCredited).toBe(false);
    expect(form.receipts[1].alreadyCredited).toBe(true);
  });
});

describe('продолжение и изменение', () => {
  it('черновик получает свежие остатки, набранное сохраняется', () => {
    const draft = c1();
    draft.rows[2].cash = '2 500';
    draft.rows[2].bank = '700';
    draft.withdrawals = [{ envelopeId: 'b', place: 'cash', kind: 'storage', amount: '500', purpose: 'Сейф' }];
    draft.released = { b: { '500': '1' }, a: { '500': '1' } };
    const later = budget([
      node('main', { totals: { cashPlan: 50_000, cashExact: 50_000, bankPlan: 900_000, bankExact: 900_000 } }),
      node('a', { totals: { cashPlan: 350_000, cashExact: 350_000, bankPlan: 100_000, bankExact: 100_000 } }),
      node('new'),
    ]);

    const sheet = rebase(draft, later);

    expect(sheet.rows.map((row) => row.envelopeId)).toEqual(['main', 'a', 'new']);
    // Нетронутые остатки (и наличные, и банк) заменены свежими.
    expect(sheet.rows[0]).toMatchObject({ cash: '500', cashInitial: '500', bank: '9\u00a0000', bankInitial: '9\u00a0000', plus: '20000', transfer: '20000' });
    // Набранные остатки (и наличные, и банк) сохранены, рядом — свежий учётный.
    expect(sheet.rows[1]).toMatchObject({ cash: '2 500', cashInitial: '3\u00a0500', bank: '700', bankInitial: '1\u00a0000', plus: '6000' });
    expect(sheet.rows[2]).toMatchObject({ cash: '0', plus: '' });
    expect(sheet.withdrawals).toEqual([]);
    expect(sheet.released).toEqual({ a: { '500': '1' } });
    expect(sheet.receipts).toEqual(draft.receipts);
  });

  it('последний документ открывается с тем, что было набрано', () => {
    const place = (plan: number): ComputedPlace => ({
      accounted: { plan, exact: plan, reconciledOn: null },
      status: 'confirmed', startPlan: plan, startExact: plan, change: 0, withdrawnPlan: 0, withdrawnActual: 0,
      endPlan: plan, endExact: plan, emptied: false, drift: 0, reconciledOn: null, differencePlan: 0, differenceExact: 0,
    });
    const computedRow = (envelopeId: string, cash: number, bank: number) => ({
      envelopeId, type: 'current' as const, isMain: envelopeId === 'main', cash: place(cash), bank: place(bank),
      plus: 0, transfer: 0, transferActual: 0, withdrawals: [], note: '', sum: 0,
    });
    const stored = {
      number: 2,
      isLast: true,
      committedAt: '2026-12-22T10:00:00+03:00',
      tree: [],
      mainEnvelopeId: 'main',
      form: {
        type: 'full', date: '2026-12-20', note: 'Заметка',
        receipts: [{ source: 'Работа', amount: '30 000', place: 'cash', kind: 'income', alreadyCredited: true }],
        rows: [
          { envelopeId: 'main', cash: { status: 'confirmed', amount: '' }, bank: { status: 'entered', amount: '12 000' }, plus: '20000', transfer: '20000', withdrawals: [], note: '' },
          { envelopeId: 'a', cash: { status: 'skipped', amount: '' }, bank: { status: 'confirmed', amount: '' }, plus: '10000', transfer: '',
            withdrawals: [{ place: 'cash', kind: 'storage', amount: '1000', purpose: 'Сейф' }], note: 'пометка' },
        ],
        notes: { atmDenominations: [5000], released: { a: { '1000': 1 } }, receipts: { '0': { '5000': 6 } } },
      },
      document: { rows: [computedRow('main', 100_000, 200_000), computedRow('a', 50_000, 0)] },
      plan: {},
    } as unknown as StoredDocument;

    const sheet = sheetFromStored(stored, family);

    expect(sheet).toMatchObject({ type: 'full', date: '2026-12-20', note: 'Заметка', atmDenominations: [5000] });
    expect(sheet.rows[0]).toMatchObject({ envelopeId: 'main', cash: '1\u00a0000', cashInitial: '1\u00a0000', bank: '12 000', bankInitial: '2\u00a0000' });
    expect(sheet.rows[2]).toMatchObject({ envelopeId: 'a', cash: '', cashInitial: '500', bank: '0', plus: '10000', note: 'пометка' });
    expect(sheet.rows.map((row) => row.note)).toEqual(['', '', 'пометка', '']);
    // Конверта «goal» в документе не было: остатки не сверялись.
    expect(sheet.rows[1]).toMatchObject({ envelopeId: 'goal', cash: '', bank: '', plus: '' });
    expect(sheet.withdrawals).toEqual([{ envelopeId: 'a', place: 'cash', kind: 'storage', amount: '1000', purpose: 'Сейф' }]);
    expect(sheet.receipts[0].notes).toEqual({ '5000': '6' });
    expect(sheet.released).toEqual({ a: { '1000': '1' } });

    // Форма, собранная из открытого документа без правок, повторяет то, что было зафиксировано.
    const { form } = toWire(sheet);
    expect(form.rows[0]).toMatchObject({ cash: { status: 'confirmed' }, bank: { status: 'entered', amount: '12 000' }, plus: '20000' });
    expect(form.rows[2]).toMatchObject({ cash: { status: 'skipped' }, bank: { status: 'confirmed' } });
    expect(form.rows[1]).toMatchObject({ cash: { status: 'skipped' }, bank: { status: 'skipped' } });
    expect(form.rows.map((row) => row.note)).toEqual([undefined, undefined, 'пометка', undefined]);
    expect(form.notes).toEqual(stored.form.notes);
    expect(form.receipts).toEqual(stored.form.receipts);
  });

  it('прошлые суммы подставляются только в пустые строки', () => {
    const sheet = newSheet(family, 'full');
    sheet.rows[3].plus = '700';

    const filled = applyHabits(sheet, { main: { plus: 2_000_000, transfer: 2_000_000 }, a: { plus: 600_000, transfer: 0 }, b: { plus: 100, transfer: 0 } });

    expect(filled.rows[0]).toMatchObject({ plus: '20\u00a0000', transfer: '20\u00a0000' });
    expect(filled.rows[1]).toMatchObject({ plus: '', transfer: '' });
    expect(filled.rows[2]).toMatchObject({ plus: '6\u00a0000', transfer: '' });
    expect(filled.rows[3]).toMatchObject({ plus: '700', transfer: '' });
  });
});

describe('примечание к строке', () => {
  it('уходит на сервер вместе со своей строкой, пустое не отправляется', () => {
    const sheet = newSheet(family, 'full');
    sheet.rows[2].note = 'мастеру до пятницы';
    sheet.rows[3].note = '   ';

    const { form, locate } = toWire(sheet);

    expect(form.rows[2]).toMatchObject({ envelopeId: 'a', note: 'мастеру до пятницы' });
    expect('note' in form.rows[0]).toBe(false);
    expect('note' in form.rows[3]).toBe(false);
    // Отказ сервера по примечанию показывается у поля этой строки.
    expect(locate('rows.2.note')).toBe('row:a:note');
  });

  it('в быстром пополнении примечание можно дать только строке с суммой', () => {
    const sheet = newSheet(family, 'quick');
    sheet.receipts[0] = { ...sheet.receipts[0], source: 'Подработка', amount: '1000', place: 'cash' };
    sheet.rows[2].plus = '1000';
    sheet.rows[2].note = 'на подарок';
    sheet.rows[3].note = 'без суммы не уйдёт';

    expect(sheet.rows.map((row) => canAnnotate('quick', row))).toEqual([false, false, true, false]);
    expect(sheet.rows.map((row) => canAnnotate('full', row))).toEqual([true, true, true, true]);
    expect(toWire(sheet).form.rows).toEqual([{ envelopeId: 'a', plus: '1000', transfer: '', withdrawals: [], note: 'на подарок' }]);
  });

  it('сохраняется в продолженном черновике, в том числе в черновике прежнего вида', () => {
    const draft = c1();
    draft.rows[2].note = 'мастеру до пятницы';
    // Черновик, сохранённый до появления примечаний: такого поля в строке нет вовсе.
    delete draft.rows[0].note;

    const sheet = rebase(draft, family);

    expect(sheet.rows.map((row) => row.note)).toEqual(['', '', 'мастеру до пятницы', '']);
    expect(toWire(draft).form.rows.map((row) => row.note)).toEqual([undefined, undefined, 'мастеру до пятницы', undefined]);
  });
});

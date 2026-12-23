import { expect, type Locator, type Page } from '@playwright/test';
import { apiCall, tabTo } from './support';

// Вымышленный бюджет из трёх листов для сценариев отчётов и PDF. Числа посчитаны вручную:
//
// 01.10 начальные остатки: счёт 10 000, дом 4 000 наличными, накопления 30 000 в банке, резерв 5 000 наличными.
// 10.10 раскладка 65 000: счёту 20 000, дому 25 000, накоплениям 15 000, резерву 5 000;
//       в сейф 1 000 из дома и 3 000 из резерва.
// 05.11 ревизия: на счёте 28 200,50, в доме 9 000; из сейфа вернулись 2 000 в дом, из дома 1 500 на поездку.

export type Row = Record<string, unknown>;

export const envelope = (id: string, name: string, type = 'current', parentId: string | null = null): Row => ({
  id, kind: 'envelope', name, parentId, type, archived: false,
});
const place = (amount?: string): Row => (amount === undefined ? { status: 'confirmed' } : { status: 'entered', amount });
export const row = (id: string, values: { plus?: string; transfer?: string; cash?: string; bank?: string; withdrawals?: Row[] } = {}): Row => ({
  envelopeId: id,
  cash: place(values.cash),
  bank: place(values.bank),
  plus: values.plus ?? '',
  transfer: values.transfer ?? '',
  withdrawals: values.withdrawals ?? [],
});

export async function commit(page: Page, form: Row, replaces?: number): Promise<void> {
  const budget = (await apiCall(page, 'GET', '/api/budget')).body;
  const sent = await apiCall(page, replaces ? 'PUT' : 'POST', '/api/budget/documents' + (replaces ? `/${replaces}` : ''), {
    stateVersion: budget.stateVersion,
    requestKey: crypto.randomUUID(),
    form,
  });
  expect(sent.status, JSON.stringify(sent.body)).toBe(replaces ? 200 : 201);
}

export async function envelopes(page: Page): Promise<void> {
  const budget = (await apiCall(page, 'GET', '/api/budget')).body;
  const tree = await apiCall(page, 'PUT', '/api/budget/tree', {
    stateVersion: budget.stateVersion,
    mainEnvelopeId: 'main',
    nodes: [
      envelope('main', 'Продукты'),
      { id: 'goals', kind: 'group', name: 'Цели', parentId: null, type: null },
      envelope('trip', 'Отпуск', 'future', 'goals'),
      envelope('savings', 'Накопления', 'savings', 'goals'),
      envelope('reserve', 'Резерв', 'reserve'),
      envelope('home', 'Дом'),
    ],
  });
  expect(tree.status).toBe(200);
}

export const initial = (): Row => ({
  type: 'initial',
  date: '2026-10-01',
  rows: [row('main', { bank: '10000' }), row('trip'), row('savings', { bank: '30000' }), row('reserve', { cash: '5000' }), row('home', { cash: '4000' })],
});

export const october = (): Row => {
  const toSafe = (amount: string): Row => ({ place: 'cash', kind: 'storage', amount, purpose: 'Сейф' });
  return {
    type: 'full',
    date: '2026-10-10',
    receipts: [
      { source: 'Работа', amount: '60000', place: 'bank', kind: 'income', alreadyCredited: true },
      { source: 'Подработка', amount: '5000', place: 'cash', kind: 'income', alreadyCredited: true },
    ],
    rows: [
      row('main', { plus: '20000', transfer: '20000', bank: '70000' }),
      row('trip'),
      row('savings', { plus: '15000', transfer: '15000' }),
      row('reserve', { plus: '5000', withdrawals: [toSafe('3000')] }),
      row('home', { plus: '25000', withdrawals: [toSafe('1000')] }),
    ],
  };
};

export const november = (homeCash = '9000'): Row => ({
  type: 'revision',
  date: '2026-11-05',
  receipts: [{ source: 'Сейф', amount: '2000', place: 'cash', kind: 'storage_return', alreadyCredited: true }],
  rows: [
    row('main', { bank: '28200,50' }),
    row('trip'),
    row('savings'),
    row('reserve'),
    row('home', { plus: '2000', cash: homeCash, withdrawals: [{ place: 'cash', kind: 'target_expense', amount: '1500', purpose: 'Поездка' }] }),
  ],
});

/** Доходит до элемента клавишей Tab и нажимает Enter. */
export async function follow(page: Page, link: Locator, key: 'Tab' | 'Shift+Tab' = 'Tab'): Promise<void> {
  await tabTo(page, link, key, 60);
  await page.keyboard.press('Enter');
}

import { expect, test, type Locator, type Page } from '@playwright/test';
import { commit, envelopes, follow, initial, november, october } from './budget';
import { apiCall, expectNothingStored, owner, tabTo, watch } from './support';

// Отчёты (R10) в браузере. Все названия и суммы вымышлены, ожидаемые числа посчитаны вручную
// на бюджете из трёх листов (e2e/budget.ts).

const MONTHS = ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];

/** Текст без неразрывных пробелов и лишних пробелов — как его читает человек. */
const clean = (text: string): string => text.replace(/[\u00a0\s]+/g, ' ').trim();

/** Карточка отчёта по её заголовку. */
function card(page: Page, heading: string): Locator {
  return page.locator('.card', { has: page.getByRole('heading', { name: heading, exact: true }) });
}

/** Таблица целиком: строки тела и подвала, в каждой — тексты ячеек. Пустые ячейки-полоски опущены. */
async function table(scope: Locator): Promise<string[][]> {
  // Данные приходят с сервера после открытия страницы.
  await expect(scope.locator('tbody tr').first()).toBeVisible();
  const rows = await scope.locator('tbody tr, tfoot tr').evaluateAll((list) =>
    list.map((tr) => Array.from(tr.children).map((cell) => (cell as HTMLElement).innerText)),
  );
  return rows.map((cells) => cells.map(clean).filter((text) => text !== ''));
}

/** Пары «название — значение» из списка фактов. */
async function facts(scope: Locator): Promise<Record<string, string>> {
  await expect(scope.locator('dl')).toBeVisible();
  const pairs = await scope.locator('dl').evaluate((list) => {
    const result: [string, string][] = [];
    let name = '';
    for (const node of Array.from(list.querySelectorAll('dt, dd'))) {
      if (node.tagName === 'DT') {
        name = (node as HTMLElement).innerText;
      } else {
        result.push([name, (node as HTMLElement).innerText]);
      }
    }
    return result;
  });
  const result: Record<string, string> = {};
  for (const [name, value] of pairs) {
    // У плитки может быть пояснение вторым значением: оно дописывается через точку с запятой.
    result[clean(name)] = result[clean(name)] === undefined ? clean(value) : `${result[clean(name)]}; ${clean(value)}`;
  }
  return result;
}

test('отчёты за месяц, квартал, год и всё время совпадают с ручным расчётом', async ({ page, request }) => {
  test.setTimeout(120_000);
  const seen = watch(page);
  await owner(page, request, 'report');
  await envelopes(page);
  await commit(page, initial());
  await commit(page, october());
  await commit(page, november());
  const today: string = (await apiCall(page, 'GET', '/api/budget')).body.today;
  const [year, month] = today.split('-').map(Number);

  // Главная: деньги по видам и ход накоплений.
  await page.reload();
  const byType = card(page, 'Деньги по видам');
  expect(await table(byType)).toEqual([
    ['текущие расходы', '9 500', '28 000 точно 28 040,50', '37 500 точно 37 540,50', '42 %'],
    ['будущие расходы', '—', '—', '—', '0 %'],
    ['резерв', '7 000', '—', '7 000', '8 %'],
    ['накопления', '—', '45 000', '45 000', '50 %'],
    ['Итого', '16 500', '73 000 точно 73 040,50', '89 500 точно 89 540,50'],
  ]);
  const savings = card(page, 'Накопления и резерв');
  // На графике подписан только последний столбец.
  await expect(savings.locator('.cap')).toHaveText('52 000 ₽');
  await expect(savings.locator('.bar')).toHaveCount(3);
  // Столбцы растут от общего основания: 35 000 и 52 000 при шкале до 60 000.
  const heights = await savings.locator('.bar').evaluateAll((bars) =>
    bars.map((bar) => Math.round((bar.getBoundingClientRect().height / (bar.parentElement as HTMLElement).getBoundingClientRect().height) * 100)),
  );
  expect(heights).toEqual([58, 87, 87]);
  // Те же числа доступны таблицей — с клавиатуры.
  await tabTo(page, savings.locator('summary'), 'Tab', 60);
  await page.keyboard.press('Enter');
  expect(await table(savings)).toEqual([
    ['№ 1. Начальная ревизия', '01.10.2026', '35 000 ₽', '49 000 ₽'],
    ['№ 2. Полная раскладка', '10.10.2026', '52 000 ₽', '110 000 ₽'],
    ['№ 3. Ревизия', '05.11.2026', '52 000 ₽', '89 500 ₽'],
  ]);

  // Отчёт за текущий месяц: листов в нём нет, остатки те же, что после последнего листа.
  await follow(page, page.getByRole('link', { name: 'Отчёт за этот месяц' }));
  await expect(page).toHaveURL('/reports');
  await expect(page.getByRole('heading', { name: `${MONTHS[month - 1]} ${year}`, exact: true })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Вид периода' }).getByRole('link', { name: 'Месяц' })).toHaveAttribute('aria-current', 'page');
  await expect(card(page, 'Листы периода')).toContainText('В этом периоде листов нет.');
  await expect(card(page, 'Потрачено, оценка')).toContainText('Недостаточно данных');
  expect(await facts(card(page, 'Итоги'))).toEqual({
    'Доход': '0 ₽',
    'Выделено конвертам': '0 ₽',
    'Потрачено, оценка': 'нет данных',
    'Отложено': '0 ₽',
  });
  expect(await facts(card(page, 'Баланс периода'))).toEqual({
    'Было на начало': '89 500 ₽',
    'Пришло': '0 ₽',
    'Изъято': '0 ₽',
    'Потрачено, оценка': 'нет данных',
    'Стало на конец': '89 500 ₽ точно 89 540,50 ₽',
  });
  // Вперёд листать некуда: текущий месяц последний.
  await expect(page.getByRole('navigation', { name: 'Соседние периоды' }).getByRole('link')).toHaveCount(1);

  // Ноябрь: открыт по адресу, дальше — только клавиатура.
  await page.goto('/reports?kind=month&year=2026&index=11');
  await expect(page.getByRole('heading', { name: 'Ноябрь 2026', exact: true })).toBeVisible();
  await expect(page.getByText('1 ноября – 30 ноября 2026')).toBeVisible();
  expect(await facts(card(page, 'Итоги'))).toEqual({
    'Доход': '0 ₽',
    'Выделено конвертам': '2 000 ₽; из них 2 000 ₽ вернулось из хранения',
    'Потрачено, оценка': '21 000 ₽',
    'Отложено': '−2 000 ₽',
  });
  expect(await table(card(page, 'Откуда пришло'))).toEqual([
    ['Сейф', 'возврат из хранения', '2 000'],
    ['Доход', '0'],
    ['Возвраты из хранения, в доход не входят', '2 000'],
  ]);
  expect(await table(card(page, 'Выделено конвертам'))).toEqual([
    ['Дом · текущие расходы', '2 000'],
    ['Итого', '2 000'],
  ]);
  // Отрезок с датами и расход по плану и по точным остаткам.
  expect(await table(card(page, 'Потрачено, оценка'))).toEqual([
    ['10 октября – 5 ноября 2026', '21 000 точно 20 959,50'],
    ['Итого', '21 000 точно 20 959,50'],
  ]);
  expect(await table(card(page, 'Изъятия'))).toEqual([
    ['Поездка', 'целевой расход', '1 500'],
    ['На хранение', '0'],
    ['На целевые расходы', '1 500'],
  ]);
  expect(await facts(card(page, 'Отложено'))).toEqual({
    'Прирост накоплений и резерва': '0 ₽',
    'Изъято на хранение': '0 ₽',
    'Возвращено из хранения': '−2 000 ₽',
    'Отложено': '−2 000 ₽',
  });
  await expect(card(page, 'Отложено')).toContainText('было 52 000 ₽, стало 52 000 ₽');
  // 110 000 + 2 000 − 1 500 − 21 000 = 89 500.
  expect(await facts(card(page, 'Баланс периода'))).toEqual({
    'Было на начало': '110 000 ₽',
    'Пришло': '+2 000 ₽',
    'Изъято': '−1 500 ₽',
    'Потрачено, оценка': '−21 000 ₽',
    'Стало на конец': '89 500 ₽ точно 89 540,50 ₽',
  });
  await expect(card(page, 'Листы периода').getByRole('link')).toHaveText(['№ 3. Ревизия от 05.11.2026']);

  // Октябрь — клавишами: ссылка «назад». Ответ сервера придержан: пока он идёт,
  // под новым заголовком не должны висеть числа ноября.
  let release = (): void => {};
  const held = new Promise<void>((resolve) => {
    release = resolve;
  });
  const octoberDigest = '**/api/budget/digest?kind=month&year=2026&index=10';
  await page.route(octoberDigest, async (route) => {
    await held;
    await route.continue();
  });
  await follow(page, page.getByRole('link', { name: '← Октябрь 2026' }));
  await expect(page).toHaveURL('/reports?kind=month&year=2026&index=10');
  await expect(page.getByRole('heading', { name: 'Октябрь 2026', exact: true })).toBeVisible();
  await expect(page.getByText('Загрузка отчёта…')).toBeVisible();
  await expect(card(page, 'Итоги')).toHaveCount(0);
  await expect(page.getByText('21 000')).toHaveCount(0);
  release();
  await expect(card(page, 'Итоги')).toBeVisible();
  await page.unroute(octoberDigest);
  expect(await facts(card(page, 'Итоги'))).toEqual({
    'Доход': '65 000 ₽',
    'Выделено конвертам': '65 000 ₽',
    'Потрачено, оценка': '0 ₽',
    'Отложено': '21 000 ₽',
  });
  expect(await table(card(page, 'Откуда пришло'))).toEqual([
    ['Работа', 'доход', '60 000'],
    ['Подработка', 'доход', '5 000'],
    ['Доход', '65 000'],
  ]);
  expect(await table(card(page, 'Выделено конвертам'))).toEqual([
    ['Продукты · текущие расходы', '20 000'],
    ['Цели / Накопления · накопления', '15 000'],
    ['Резерв · резерв', '5 000'],
    ['Дом · текущие расходы', '25 000'],
    ['Итого', '65 000'],
  ]);
  // Отрезок 10 октября – 5 ноября закончился в ноябре: в октябре его нет.
  expect(await table(card(page, 'Потрачено, оценка'))).toEqual([
    ['1 октября – 10 октября 2026', '0'],
    ['Итого', '0'],
  ]);
  expect(await table(card(page, 'Изъятия'))).toEqual([
    ['Сейф', 'на хранение', '4 000'],
    ['На хранение', '4 000'],
    ['На целевые расходы', '0'],
  ]);
  expect(await facts(card(page, 'Отложено'))).toEqual({
    'Прирост накоплений и резерва': '+17 000 ₽',
    'Изъято на хранение': '+4 000 ₽',
    'Возвращено из хранения': '0 ₽',
    'Отложено': '21 000 ₽',
  });
  // 0 + 49 000 + 65 000 − 4 000 = 110 000.
  expect(await facts(card(page, 'Баланс периода'))).toEqual({
    'Было на начало': 'листов ещё не было',
    'Начальные остатки': '+49 000 ₽',
    'Пришло': '+65 000 ₽',
    'Изъято': '−4 000 ₽',
    'Потрачено, оценка': '0 ₽',
    'Стало на конец': '110 000 ₽',
  });
  await expect(card(page, 'Листы периода').getByRole('link')).toHaveText([
    '№ 1. Начальная ревизия от 01.10.2026',
    '№ 2. Полная раскладка от 10.10.2026',
  ]);
  // Раньше первого листа листать некуда.
  await expect(page.getByRole('link', { name: /^← / })).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Ноябрь 2026 →' })).toBeVisible();

  // Квартал: сумма октября и ноября.
  await follow(page, page.getByRole('link', { name: 'Квартал', exact: true }), 'Shift+Tab');
  await expect(page).toHaveURL('/reports?kind=quarter&year=2026&index=4');
  await expect(page.getByRole('heading', { name: '4 квартал 2026', exact: true })).toBeVisible();
  const total = {
    'Доход': '65 000 ₽',
    'Выделено конвертам': '67 000 ₽; из них 2 000 ₽ вернулось из хранения',
    'Потрачено, оценка': '21 000 ₽',
    'Отложено': '19 000 ₽',
  };
  expect(await facts(card(page, 'Итоги'))).toEqual(total);
  expect(await table(card(page, 'Потрачено, оценка'))).toEqual([
    ['1 октября – 10 октября 2026', '0'],
    ['10 октября – 5 ноября 2026', '21 000 точно 20 959,50'],
    ['Итого', '21 000 точно 20 959,50'],
  ]);
  expect((await table(card(page, 'Выделено конвертам'))).at(-2)).toEqual(['Дом · текущие расходы', '27 000']);
  await expect(card(page, 'Листы периода').getByRole('link')).toHaveCount(3);

  // Год и всё время.
  await follow(page, page.getByRole('link', { name: 'Год', exact: true }), 'Shift+Tab');
  await expect(page).toHaveURL('/reports?kind=year&year=2026');
  await expect(page.getByRole('heading', { name: '2026 год', exact: true })).toBeVisible();
  expect(await facts(card(page, 'Итоги'))).toEqual(total);
  await follow(page, page.getByRole('link', { name: 'Всё время', exact: true }), 'Shift+Tab');
  await expect(page).toHaveURL('/reports?kind=all');
  await expect(page.getByRole('heading', { name: 'Всё время', exact: true })).toBeVisible();
  expect(await facts(card(page, 'Итоги'))).toEqual(total);
  expect(await facts(card(page, 'Баланс периода'))).toEqual({
    'Было на начало': 'листов ещё не было',
    'Начальные остатки': '+49 000 ₽',
    'Пришло': '+67 000 ₽',
    'Изъято': '−5 500 ₽',
    'Потрачено, оценка': '−21 000 ₽',
    'Стало на конец': '89 500 ₽ точно 89 540,50 ₽',
  });
  // У «всего времени» соседних периодов нет.
  await expect(page.getByRole('navigation', { name: 'Соседние периоды' })).toHaveCount(0);

  // Последний лист исправлен: в доме оказалось 12 000, а не 9 000. Отчёт показывает новую версию.
  await commit(page, november('12000'), 3);
  await page.goto('/reports?kind=month&year=2026&index=11');
  expect(await table(card(page, 'Потрачено, оценка'))).toEqual([
    ['10 октября – 5 ноября 2026', '18 000 точно 17 959,50'],
    ['Итого', '18 000 точно 17 959,50'],
  ]);
  // Из листа периода можно перейти к самому листу.
  await follow(page, card(page, 'Листы периода').getByRole('link'));
  await expect(page).toHaveURL('/documents/3');

  // Неверный адрес показывает текущий месяц, а не ошибку.
  await page.goto('/reports?kind=month&year=2026&index=13');
  await expect(page.getByRole('heading', { name: `${MONTHS[month - 1]} ${year}`, exact: true })).toBeVisible();

  await expectNothingStored(page);
  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

test('до первой пары сверок отчёт честно говорит, что данных мало; чужие отчёты не видны', async ({ page, request, browser }) => {
  test.setTimeout(120_000);
  const seen = watch(page);
  await owner(page, request, 'report-a');

  // Листов ещё нет.
  await follow(page, page.getByRole('link', { name: 'Отчёты', exact: true }));
  await expect(page.getByText('Листов пока нет. Отчёт появится после первого листа.')).toBeVisible();

  // Начальные остатки и одно быстрое пополнение: пересчёт остатков был всего один.
  await envelopes(page);
  await commit(page, initial());
  await commit(page, {
    type: 'quick',
    date: '2026-10-20',
    receipts: [{ source: 'Подработка', amount: '3000', place: 'cash', kind: 'income', alreadyCredited: true }],
    rows: [{ envelopeId: 'home', cash: { status: 'skipped' }, bank: { status: 'skipped' }, plus: '3000', transfer: '', withdrawals: [] }],
  });
  await page.goto('/reports?kind=month&year=2026&index=10');
  // Выделенное известно, потраченное — нет: это не ноль, а отсутствие данных.
  expect(await facts(card(page, 'Итоги'))).toEqual({
    'Доход': '3 000 ₽',
    'Выделено конвертам': '3 000 ₽',
    'Потрачено, оценка': 'нет данных',
    'Отложено': '0 ₽',
  });
  await expect(card(page, 'Потрачено, оценка')).toContainText('Недостаточно данных');
  await expect(card(page, 'Потрачено, оценка').locator('table')).toHaveCount(0);
  expect(await facts(card(page, 'Баланс периода'))).toEqual({
    'Было на начало': 'листов ещё не было',
    'Начальные остатки': '+49 000 ₽',
    'Пришло': '+3 000 ₽',
    'Изъято': '0 ₽',
    'Потрачено, оценка': 'нет данных',
    'Стало на конец': '52 000 ₽',
  });

  // Второй владелец в своём браузере: чужих источников, конвертов и сумм у него нет.
  const context = await browser.newContext();
  const other = await context.newPage();
  const otherSeen = watch(other);
  await owner(other, request, 'report-b');
  await other.goto('/reports?kind=month&year=2026&index=10');
  await expect(other.getByText('Листов пока нет. Отчёт появится после первого листа.')).toBeVisible();
  await expect(other.getByText('Подработка')).toHaveCount(0);
  await expect(other.getByText('Дом')).toHaveCount(0);
  const theirs = (await apiCall(other, 'GET', '/api/budget/digest?kind=all')).body;
  expect(theirs.range).toBeNull();
  expect(theirs.sources).toEqual([]);
  expect((await apiCall(other, 'GET', '/api/budget/dashboard')).body.timeline).toEqual([]);
  await expectNothingStored(other);
  expect(otherSeen.foreign).toEqual([]);
  expect(otherSeen.errors).toEqual([]);
  await context.close();

  // Гость отчётов не видит: страница уводит на вход, сервер отвечает отказом.
  const guest = await browser.newContext();
  const outside = await guest.newPage();
  await outside.goto('/reports?kind=all');
  await expect(outside).toHaveURL('/login');
  expect((await outside.request.get('http://localhost:8080/api/budget/digest?kind=all', { headers: { Accept: 'application/json' } })).status()).toBe(401);
  await guest.close();

  await expectNothingStored(page);
  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

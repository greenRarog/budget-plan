import { expect, test, type Page } from '@playwright/test';
import { apiCall, cell, expectNothingStored, owner, tabTo, watch } from './support';

// Все названия и суммы вымышлены.

/** Конверты и листы, подготовленные через сервер: для сценариев, где проверяется не сам ввод. */
async function prepare(page: Page): Promise<void> {
  const envelope = (id: string, name: string, type = 'current') => ({ id, kind: 'envelope', name, parentId: null, type, archived: false });
  const row = (id: string, plus = '', transfer = '', bank?: string) => ({
    envelopeId: id,
    cash: { status: 'confirmed' },
    bank: bank === undefined ? { status: 'confirmed' } : { status: 'entered', amount: bank },
    plus,
    transfer,
    withdrawals: [],
  });
  const budget = (await apiCall(page, 'GET', '/api/budget')).body;
  const tree = await apiCall(page, 'PUT', '/api/budget/tree', {
    stateVersion: budget.stateVersion,
    mainEnvelopeId: 'main',
    nodes: [envelope('main', 'Продукты'), envelope('goal', 'Отпуск', 'future'), envelope('a', 'Ремонт'), envelope('b', 'Резерв', 'reserve')],
  });
  expect(tree.status).toBe(200);
  const first = await apiCall(page, 'POST', '/api/budget/documents', {
    stateVersion: tree.body.stateVersion,
    requestKey: crypto.randomUUID(),
    form: { type: 'initial', date: budget.today, rows: [row('main'), row('goal'), row('a'), row('b')] },
  });
  expect(first.status).toBe(201);
  const second = await apiCall(page, 'POST', '/api/budget/documents', {
    stateVersion: first.body.stateVersion,
    requestKey: crypto.randomUUID(),
    form: {
      type: 'full',
      date: budget.today,
      receipts: [
        { source: 'Работа', amount: '30 000', place: 'bank', kind: 'income', alreadyCredited: true },
        { source: 'Подработка', amount: '5 000', place: 'cash', kind: 'income', alreadyCredited: true },
      ],
      rows: [row('main', '20000', '20000', '30000'), row('goal', '5000', '5000'), row('a', '6000'), { ...row('b', '4000'), note: 'из премии' }],
    },
  });
  expect(second.status).toBe(201);
}

test('конверты, начальные остатки и полная раскладка — только с клавиатуры', async ({ page, request }) => {
  test.setTimeout(120_000);
  const seen = watch(page);
  // Запросы на запись листа: по ним видно, что лишнего на сервер не уходит.
  const commits: string[] = [];
  page.on('request', (sent) => {
    if (sent.method() !== 'GET' && /^\/api\/budget\/documents(\/\d+)?$/.test(new URL(sent.url()).pathname)) {
      commits.push(sent.method());
    }
  });
  await owner(page, request, 'sheet');

  // Конверты: три уровня не нужны, хватит группы и конверта в ней.
  await tabTo(page, page.getByRole('link', { name: 'Завести конверты' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/envelopes');
  const addEnvelope = page.getByRole('button', { name: 'Добавить конверт' });
  const names = page.getByRole('textbox', { name: 'Название конверта' });

  await tabTo(page, addEnvelope);
  await page.keyboard.press('Enter');
  await expect(names.nth(0)).toBeFocused();
  await page.keyboard.type('Продукты');

  await tabTo(page, addEnvelope, 'Tab', 150);
  await page.keyboard.press('Enter');
  await expect(names.nth(1)).toBeFocused();
  await page.keyboard.type('Отпуск');
  await tabTo(page, page.getByRole('combobox', { name: 'Тип: Отпуск' }));
  await page.keyboard.press('ArrowDown');
  await expect(page.getByRole('combobox', { name: 'Тип: Отпуск' })).toHaveValue('future');

  await tabTo(page, page.getByRole('button', { name: 'Добавить группу' }), 'Tab', 150);
  await page.keyboard.press('Enter');
  await expect(page.getByRole('textbox', { name: 'Название группы' })).toBeFocused();
  await page.keyboard.type('Дом');

  await tabTo(page, addEnvelope, 'Tab', 150);
  await page.keyboard.press('Enter');
  await expect(names.nth(2)).toBeFocused();
  await page.keyboard.type('Ремонт');
  await tabTo(page, page.getByRole('combobox', { name: 'В группе: Ремонт' }));
  await page.keyboard.press('ArrowDown');
  await expect(page.getByRole('combobox', { name: 'В группе: Ремонт' })).toHaveValue(/.+/);
  // Строка переехала в группу, фокус остался на ней.
  await expect(names.nth(2)).toBeFocused();

  await tabTo(page, addEnvelope, 'Tab', 150);
  await page.keyboard.press('Enter');
  await expect(names.nth(3)).toBeFocused();
  await page.keyboard.type('Резерв');
  await tabTo(page, page.getByRole('combobox', { name: 'Тип: Резерв' }));
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await expect(page.getByRole('combobox', { name: 'Тип: Резерв' })).toHaveValue('reserve');

  // Основной конверт выбирается из списка: первая строка — «Продукты».
  await tabTo(page, page.getByLabel('Основной конверт'), 'Tab', 150);
  await page.keyboard.press('ArrowDown');
  await expect(page.getByLabel('Основной конверт')).toHaveValue(/.+/);
  await expect(page.getByRole('row', { name: /основной/ })).toHaveCount(1);
  await expect(page.getByText('Есть несохранённые изменения.')).toBeVisible();
  await tabTo(page, page.getByRole('button', { name: 'Сохранить' }), 'Tab', 150);
  await page.keyboard.press('Enter');
  await expect(page.getByText('Сохранено.')).toBeVisible();
  await expect(page.getByText('Есть несохранённые изменения.')).toHaveCount(0);

  // Начальная ревизия: Enter ведёт вниз по столбцу, в конце столбца — к следующему.
  await tabTo(page, page.getByRole('link', { name: 'Внести начальные остатки' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents/new?type=initial');
  await expect(page.getByRole('heading', { name: 'Начальная ревизия' })).toBeVisible();
  await expect(cell(page, 'Продукты', 'остаток наличными')).toBeFocused();
  await page.keyboard.type('3000');
  await page.keyboard.press('Enter');
  await expect(cell(page, 'Отпуск', 'остаток наличными')).toBeFocused();
  await page.keyboard.press('ArrowDown');
  await expect(cell(page, 'Ремонт', 'остаток наличными')).toBeFocused();
  await page.keyboard.type('1000');
  await page.keyboard.press('ArrowUp');
  await expect(cell(page, 'Отпуск', 'остаток наличными')).toBeFocused();
  await page.keyboard.press('Enter');
  await page.keyboard.press('Enter');
  await expect(cell(page, 'Резерв', 'остаток наличными')).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(cell(page, 'Продукты', 'остаток в банке')).toBeFocused();
  // Копейки сохраняются рядом с округлённым остатком.
  await page.keyboard.type('19 960,5');
  const commit = page.getByRole('button', { name: 'Зафиксировать' });
  await page.keyboard.press('Control+Enter');
  await expect(commit).toBeFocused();
  await expect(page.getByText('Начальные остатки')).toBeVisible();
  await expect(commit).toHaveAttribute('aria-disabled', 'false');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents/1?done=1');
  await expect(page.getByRole('heading', { name: /Лист № 1\. Начальная ревизия от/ })).toBeFocused();
  expect(commits).toEqual(['POST']);
  await expect(page.getByText('Лист зафиксирован.')).toBeVisible();

  // Остатки на главной: округлённый остаток и точный рядом.
  await tabTo(page, page.getByRole('link', { name: 'К бюджету' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/');
  const balances = page.getByRole('table', { name: 'Остатки по конвертам, ₽' });
  const products = balances.getByRole('row', { name: /^Продукты/ });
  await expect(products).toContainText('3 000');
  await expect(products).toContainText('20 000 точно 19 960,50');
  await expect(balances.getByRole('row', { name: /^Дом/ })).toContainText('1 000');
  await expect(balances.getByRole('row', { name: /^Итого/ })).toContainText('24 000 точно 23 960,50');
  // Сводка по видам конвертов на той же странице даёт тот же итог.
  const byType = page.getByRole('table', { name: 'Остатки по видам конвертов и местам хранения, ₽' });
  await expect(byType.getByRole('row', { name: /^Итого/ })).toContainText('24 000 точно 23 960,50');

  // Полная раскладка: 30 000 на карту и 5 000 наличными.
  await tabTo(page, page.getByRole('link', { name: 'Полная раскладка' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents/new?type=full');
  await expect(page.getByLabel('Источник')).toBeFocused();
  await page.keyboard.type('Работа');
  await page.keyboard.press('Tab');
  await page.keyboard.type('30 000');
  await tabTo(page, page.getByRole('button', { name: 'Добавить поступление' }));
  await page.keyboard.press('Enter');
  await expect(page.getByLabel('Источник').nth(1)).toBeFocused();
  await page.keyboard.type('Подработка');
  await page.keyboard.press('Tab');
  await page.keyboard.type('5000');
  await page.keyboard.press('Tab');
  await page.keyboard.press('ArrowDown');
  await expect(page.getByLabel('Куда пришло').nth(1)).toHaveValue('cash');

  // Остатки подставлены из учёта. Меняется только то, что изменилось: зарплата уже на карте.
  await expect(cell(page, 'Продукты', 'остаток наличными')).toHaveValue('3\u00a0000');
  await expect(cell(page, 'Продукты', 'остаток в банке')).toHaveValue('20\u00a0000');
  await tabTo(page, cell(page, 'Продукты', 'остаток в банке'));
  await page.keyboard.type('49960,5');
  await expect(page.getByText('было 20 000')).toBeVisible();
  await page.keyboard.press('Tab');
  await page.keyboard.type('20000');
  await page.keyboard.press('Tab');
  await page.keyboard.type('20000');
  await tabTo(page, cell(page, 'Отпуск', 'плюс'));
  await page.keyboard.type('5000');
  await page.keyboard.press('Tab');
  await page.keyboard.type('5000');
  // Суммы — в сотнях: шаг раскладки 100 ₽.
  await tabTo(page, cell(page, 'Ремонт', 'плюс'));
  await page.keyboard.type('6300');
  await page.keyboard.press('Enter');
  await expect(cell(page, 'Резерв', 'плюс')).toBeFocused();
  await page.keyboard.type('3500');

  // Недораспределено 200 ₽: это видно сразу, а зафиксировать нельзя.
  await expect(page.getByText('осталось распределить 200 ₽')).toBeVisible();
  await expect(page.getByText('Осталось распределить 200 ₽.')).toBeVisible();
  await page.keyboard.press('Control+Enter');
  await expect(commit).toBeFocused();
  await expect(commit).toHaveAttribute('aria-disabled', 'true');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents/new?type=full');
  await expect(page.getByText('Сначала исправьте то, что мешает.')).toBeVisible();
  // Лист с нарушением на сервер даже не отправляется.
  await page.waitForTimeout(500);
  expect(commits).toEqual(['POST']);

  // Неверная запись суммы отмечается у поля.
  await tabTo(page, cell(page, 'Резерв', 'плюс'), 'Shift+Tab', 150);
  await page.keyboard.type('3700,555');
  await expect(page.getByText('Не больше двух знаков после запятой.')).toBeVisible();
  await expect(cell(page, 'Резерв', 'плюс')).toHaveAttribute('aria-invalid', 'true');
  // Наличные с полтинником купюрами не разложить: об этом сказано у строки.
  await page.keyboard.press('ControlOrMeta+a');
  await page.keyboard.type('3750');
  await expect(page.getByText('наличные должны быть кратны 100 ₽.')).toBeVisible();
  await page.keyboard.press('ControlOrMeta+a');
  await page.keyboard.type('3700');
  await expect(page.getByText('наличные должны быть кратны 100 ₽.')).toHaveCount(0);
  await expect(page.getByText('осталось распределить 0 ₽')).toBeVisible();
  // Пришедшая наличными купюра 5 000 идёт в «Ремонт», остальное банкомат выдаёт мелкими купюрами, включая 200 и 100 ₽.
  await expect(page.getByText('Снять в банкомате 5 000 ₽ — купюры: 2 000 × 1, 1 000 × 2, 500 × 1, 200 × 2, 100 × 1')).toBeVisible();
  await expect(page.getByText('После фиксации лист № 1')).toBeVisible();
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('7 300');
  // В листе банкомат по умолчанию выдаёт все шесть номиналов: галочки лежат в свёрнутом блоке «Купюры».
  const atmNotes = page.locator('details', { hasText: 'Банкомат выдаёт' }).locator('input[type="checkbox"]');
  await expect(atmNotes).toHaveCount(6);
  for (let index = 0; index < 6; index++) {
    await expect(atmNotes.nth(index)).toBeChecked();
  }

  // Примечание к строке: блок раскрывается клавишей Enter, пометка относится к своему конверту.
  await expect(page.getByLabel('Ремонт: примечание')).toBeHidden();
  await tabTo(page, page.getByText('Примечания к строкам', { exact: true }), 'Tab', 150);
  await page.keyboard.press('Enter');
  await tabTo(page, page.getByLabel('Ремонт: примечание'), 'Tab', 10);
  await page.keyboard.type('мастеру до пятницы');

  // Двойное нажатие создаёт один лист.
  await page.keyboard.press('Control+Enter');
  await expect(commit).toHaveAttribute('aria-disabled', 'false');
  await Promise.all([page.keyboard.press('Enter'), page.keyboard.press('Enter')]);
  await expect(page).toHaveURL('/documents/2?done=1');
  // Второе нажатие не ушло на сервер: запрос на запись ровно один.
  expect(commits).toEqual(['POST', 'POST']);
  await expect(page.getByRole('heading', { name: /Лист № 2\. Полная раскладка от/ })).toBeFocused();
  const steps = page.getByRole('listitem');
  await expect(steps.filter({ hasText: 'Снять в банкомате 5 000 ₽ — купюры: 2 000 × 1, 1 000 × 2, 500 × 1, 200 × 2, 100 × 1' })).toHaveCount(1);
  await expect(steps.filter({ hasText: 'На основном счёте должно остаться 40 000 ₽ (на деле 39 960,50 ₽)' })).toHaveCount(1);
  // Что положить в конверты и перевести на счета, видно из таблицы листа: в список это не выносится.
  await expect(page.getByText('Перевести с основного счёта')).toHaveCount(0);
  await expect(page.getByText('Положить в конверт')).toHaveCount(0);
  await expect(page.locator('ol.steps > li')).toHaveCount(2);
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('6 300');
  await expect(page.getByRole('row', { name: /^Резерв/ })).toContainText('3 700');
  await expect(page.getByRole('row', { name: /^Отпуск/ })).toContainText('5 000');
  await expect(page.getByText('Внести наличные')).toHaveCount(0);
  await expect(page.getByText('Работа — 30 000 ₽, на карту')).toBeVisible();
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('мастеру до пятницы');
  await expect(page.getByText('мастеру до пятницы')).toHaveCount(1);
  // Зарплата уже была на карте: остаток до неё совпал с учётом, расхождения нет, копейки сохранены.
  const main = page.getByRole('row', { name: /^Продукты/ });
  await expect(main).toContainText('20 000 точно 19 960,50');
  await expect(main).toContainText('40 000 точно 39 960,50');
  await expect(page.getByText('по учёту')).toHaveCount(0);
  await expect(steps.filter({ hasText: 'На основном счёте должно остаться 40 000 ₽ (на деле 39 960,50 ₽)' })).toHaveCount(1);

  // История: два листа, изменить можно только последний.
  await tabTo(page, page.getByRole('link', { name: 'Все листы' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents');
  await expect(page.getByRole('row')).toHaveCount(3);
  await expect(page.getByRole('row', { name: /№ 2/ })).toContainText('последний, можно изменить');
  await expect(page.getByRole('row', { name: /№ 2/ })).toContainText('35 000');
  await expect(page.getByRole('row', { name: /№ 1/ })).not.toContainText('можно изменить');

  // Следующий лист помнит источники и предлагает прошлые суммы.
  await tabTo(page, page.getByRole('link', { name: 'Быстрое пополнение' }));
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading', { name: 'Быстрое пополнение' })).toBeVisible();
  await expect(page.locator('datalist#sources option')).toHaveCount(2);
  await expect(page.getByRole('button', { name: 'Подставить суммы прошлого листа' })).toBeVisible();
  await expect(cell(page, 'Продукты', 'остаток наличными')).toHaveCount(0);

  await expectNothingStored(page);
  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

test('изменение и удаление последнего листа, черновик и вторая вкладка', async ({ page, request, context }) => {
  test.setTimeout(120_000);
  const seen = watch(page);
  await owner(page, request, 'edit');
  await prepare(page);

  // Последний лист открывается с тем, что было набрано, и меняется.
  await page.goto('/documents/2');
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('6 000');
  await expect(page.getByText('Снять в банкомате 5 000 ₽')).toBeVisible();
  await tabTo(page, page.getByRole('link', { name: 'Изменить лист' }), 'Tab', 60);
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents/2/edit');
  await expect(page.getByRole('heading', { name: 'Изменение листа № 2' })).toBeVisible();
  await expect(page.getByLabel('Сумма, ₽').first()).toHaveValue('30 000');
  await expect(cell(page, 'Продукты', 'остаток в банке')).toHaveValue('30000');
  await expect(cell(page, 'Ремонт', 'плюс')).toHaveValue('6000');
  // У листа уже есть примечание к строке: блок примечаний раскрыт сам.
  await expect(page.getByLabel('Резерв: примечание')).toBeVisible();
  await expect(page.getByLabel('Резерв: примечание')).toHaveValue('из премии');
  await expect(page.getByLabel('Ремонт: примечание')).toHaveValue('');
  await tabTo(page, cell(page, 'Ремонт', 'плюс'), 'Tab', 60);
  await page.keyboard.type('7000');
  await page.keyboard.press('Enter');
  await expect(cell(page, 'Резерв', 'плюс')).toBeFocused();
  await page.keyboard.type('3000');
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('7 000');
  const save = page.getByRole('button', { name: 'Сохранить изменения' });
  await page.keyboard.press('Control+Enter');
  await expect(save).toHaveAttribute('aria-disabled', 'false');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents/2?done=1');
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('7 000');
  await expect(page.getByRole('row', { name: /^Ремонт/ })).not.toContainText('6 000');
  await expect(page.getByRole('row', { name: /^Резерв/ })).toContainText('3 000');
  // Примечание, которого не касались, после изменения листа осталось при своей строке.
  await expect(page.getByRole('row', { name: /^Резерв/ })).toContainText('из премии');
  await page.goto('/documents');
  await expect(page.getByRole('row')).toHaveCount(3);

  // Черновик хранится на сервере: после перезагрузки набранное на месте, а в браузере пусто.
  await page.goto('/documents/new?type=quick');
  await expect(page.getByLabel('Источник')).toBeFocused();
  await page.keyboard.type('Подработка');
  await page.keyboard.press('Tab');
  await page.keyboard.type('1 000');
  await tabTo(page, cell(page, 'Ремонт', 'плюс'), 'Tab', 60);
  await page.keyboard.type('1000');
  await expect(page.getByText('Черновик сохранён.')).toBeVisible();
  await expectNothingStored(page);
  await page.reload();
  await expect(page.getByText('Продолжен незаконченный лист.')).toBeVisible();
  await expect(page.getByLabel('Источник')).toHaveValue('Подработка');
  await expect(cell(page, 'Ремонт', 'плюс')).toHaveValue('1000');

  // Вторая вкладка с тем же состоянием фиксирует свой лист первой.
  const second = await context.newPage();
  await second.goto('/documents/new?type=revision');
  await expect(second.getByRole('heading', { name: 'Ревизия' })).toBeVisible();
  await cell(second, 'Ремонт', 'плюс').focus();
  await second.keyboard.type('-1000');
  await second.keyboard.press('Enter');
  await second.keyboard.type('1000');
  await second.keyboard.press('Control+Enter');
  await expect(second.getByRole('button', { name: 'Зафиксировать' })).toHaveAttribute('aria-disabled', 'false');
  await second.keyboard.press('Enter');
  await expect(second).toHaveURL('/documents/3?done=1');
  await second.close();

  // Первая вкладка устарела: её лист не записан, после обновления он на месте и фиксируется.
  await page.keyboard.press('Control+Enter');
  await expect(page.getByRole('button', { name: 'Зафиксировать' })).toHaveAttribute('aria-disabled', 'false');
  await page.keyboard.press('Enter');
  await expect(page.getByText('Бюджет изменился в другой вкладке. Обновите страницу.')).toBeVisible();
  await expect(page).toHaveURL('/documents/new?type=quick');
  // Ревизия во второй вкладке стёрла черновик, поэтому до обновления он сохраняется заново.
  await tabTo(page, page.getByLabel('Заметка'), 'Shift+Tab', 80);
  await page.keyboard.type('после обновления');
  await expect(page.getByText('Черновик сохранён.')).toBeVisible();
  await page.waitForTimeout(1500);
  await tabTo(page, page.getByRole('button', { name: 'Обновить страницу' }), 'Tab', 80);
  await page.keyboard.press('Enter');
  await expect(page.getByText('Продолжен незаконченный лист.')).toBeVisible();
  await expect(page.getByLabel('Заметка')).toHaveValue('после обновления');
  await expect(cell(page, 'Ремонт', 'плюс')).toHaveValue('1000');
  await page.getByRole('button', { name: 'Зафиксировать' }).focus();
  await expect(page.getByRole('button', { name: 'Зафиксировать' })).toHaveAttribute('aria-disabled', 'false');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents/4?done=1');
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('1 000');
  // Деньги пришли на карту, конверту нужны наличные: в списке только банкомат.
  await expect(page.getByText('Снять в банкомате 1 000 ₽ — купюры: 1 000 × 1')).toBeVisible();
  await expect(page.getByText('Положить в конверт')).toHaveCount(0);
  await expect(page.locator('ol.steps > li')).toHaveCount(1);

  // После фиксации черновика больше нет: новый лист открывается пустым.
  await page.goto('/documents/new?type=quick');
  await expect(page.getByLabel('Источник')).toBeFocused();
  await expect(page.getByLabel('Источник')).toHaveValue('');
  await expect(page.getByText('Продолжен незаконченный лист.')).toHaveCount(0);
  // Незаконченный лист можно бросить и начать заново.
  await page.keyboard.type('Ошибочный ввод');
  await expect(page.getByText('Черновик сохранён.')).toBeVisible();
  await page.reload();
  await expect(page.getByLabel('Источник')).toHaveValue('Ошибочный ввод');
  await tabTo(page, page.getByRole('button', { name: 'Начать заново' }), 'Tab', 60);
  await page.keyboard.press('Enter');
  await expect(page.getByLabel('Источник')).toHaveValue('');
  await expect(page.getByText('Продолжен незаконченный лист.')).toHaveCount(0);
  await page.reload();
  await expect(page.getByLabel('Источник')).toBeFocused();
  await expect(page.getByLabel('Источник')).toHaveValue('');

  // Прежний лист изменить нельзя: ни кнопки, ни страницы изменения.
  await page.goto('/documents/3');
  await expect(page.getByText('Изменить его уже нельзя.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Изменить лист' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Удалить лист' })).toHaveCount(0);
  await page.goto('/documents/3/edit');
  await expect(page.getByRole('heading', { name: 'Лист № 3 изменить нельзя' })).toBeVisible();

  // Удаление последнего листа: сначала вопрос, фокус на безопасной кнопке.
  await page.goto('/documents/4');
  await tabTo(page, page.getByRole('button', { name: 'Удалить лист' }), 'Tab', 60);
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Не удалять' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: 'Удалить лист' })).toBeVisible();
  await tabTo(page, page.getByRole('button', { name: 'Удалить лист' }), 'Tab', 60);
  await page.keyboard.press('Enter');
  await page.keyboard.press('Tab');
  await expect(page.getByRole('button', { name: 'Да, удалить лист № 4' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/documents?deleted=4');
  await expect(page.getByText('Лист № 4 удалён. Остатки вернулись к состоянию до него.')).toBeVisible();
  await expect(page.getByRole('row')).toHaveCount(4);
  await page.goto('/');
  // Ремонт: 7 000 после изменения листа, минус 1 000 ревизией; быстрый лист удалён.
  await expect(page.getByRole('row', { name: /^Ремонт/ })).toContainText('6 000');
  await expect(page.getByRole('row', { name: /^Резерв/ })).toContainText('4 000');

  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

test('второй владелец не видит чужих конвертов и листов', async ({ page, request, browser }) => {
  test.setTimeout(120_000);
  await owner(page, request, 'first');
  await prepare(page);
  await page.goto('/');
  await expect(page.getByRole('row', { name: /^Продукты/ })).toBeVisible();

  const other = await browser.newContext();
  const stranger = await other.newPage();
  await owner(stranger, request, 'second');
  await expect(stranger.getByRole('heading', { name: 'Документов пока нет' })).toBeVisible();
  await expect(stranger.getByText('Продукты')).toHaveCount(0);
  await stranger.goto('/documents');
  await expect(stranger.getByText('Листов пока нет.')).toBeVisible();
  await stranger.goto('/documents/2');
  await expect(stranger.getByText('Листа № 2 нет.')).toBeVisible();
  await stranger.goto('/documents/2/edit');
  await expect(stranger.getByText('Не найдено.')).toBeVisible();
  await stranger.goto('/envelopes');
  await expect(stranger.getByText('Конвертов пока нет. Добавьте первый.')).toBeVisible();
  await other.close();
});

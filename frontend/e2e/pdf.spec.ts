import { readFileSync } from 'node:fs';
import { expect, test, type Download, type Locator, type Page } from '@playwright/test';
import { commit, envelopes, initial, november, october } from './budget';
import { apiCall, expectNothingStored, owner, tabTo, watch } from './support';

// PDF и печать (R11) в браузере, только с клавиатуры. Все названия и суммы вымышлены.
// Что именно написано в PDF, проверяют серверные тесты: они достают текст из файла и сверяют
// с тем же ручным расчётом, по которому сценарий отчётов сверяет экран. Здесь проверяется путь
// человека: кнопка, имя файла, сам файл, отказ, двойное нажатие, печать страницы.

/** Нажимает Enter на кнопке и возвращает скачанный файл. */
async function save(page: Page, button: Locator): Promise<{ download: Download; bytes: Buffer }> {
  await tabTo(page, button, 'Tab', 60);
  const [download] = await Promise.all([page.waitForEvent('download'), page.keyboard.press('Enter')]);
  const path = await download.path();
  return { download, bytes: readFileSync(path) };
}

function expectPdf(bytes: Buffer): void {
  expect(bytes.subarray(0, 5).toString('latin1')).toBe('%PDF-');
  expect(bytes.subarray(-6).toString('latin1')).toContain('%%EOF');
  // Настоящий документ со встроенным шрифтом, а не пустая страница.
  expect(bytes.length).toBeGreaterThan(8_000);
}

async function threeSheets(page: Page): Promise<void> {
  await envelopes(page);
  await commit(page, initial());
  await commit(page, october());
  await commit(page, november());
}

test('PDF листа, отчётов и пустого бланка скачиваются с клавиатуры', async ({ page, request }) => {
  test.setTimeout(120_000);
  const seen = watch(page);
  const email = await owner(page, request, 'pdf');
  await threeSheets(page);
  const asked: string[] = [];
  page.on('request', (sent) => {
    if (new URL(sent.url()).pathname.endsWith('/pdf')) {
      asked.push(new URL(sent.url()).pathname + new URL(sent.url()).search);
    }
  });

  // Лист.
  await page.goto('/documents/3');
  await expect(page.getByRole('heading', { name: 'Лист № 3. Ревизия от 05.11.2026' })).toBeVisible();
  const sheetButton = page.getByRole('button', { name: 'Скачать PDF листа' });
  const sheet = await save(page, sheetButton);
  expect(sheet.download.suggestedFilename()).toBe('list-3-2026-11-05.pdf');
  expectPdf(sheet.bytes);
  await expect(page.getByText('Файл list-3-2026-11-05.pdf передан браузеру.')).toBeVisible();
  // Фокус остался на кнопке: с клавиатуры можно продолжать без поиска места на странице.
  await expect(sheetButton).toBeFocused();
  // В свойствах и в самом файле нет почты владельца.
  expect(sheet.bytes.includes(Buffer.from(email, 'latin1'))).toBe(false);
  expect(sheet.bytes.includes(Buffer.from('example.test', 'latin1'))).toBe(false);

  // Старый лист тоже печатается.
  await page.goto('/documents/1');
  const first = await save(page, page.getByRole('button', { name: 'Скачать PDF листа' }));
  expect(first.download.suggestedFilename()).toBe('list-1-2026-10-01.pdf');
  expectPdf(first.bytes);

  // Отчёты: все четыре вида периода.
  for (const [query, name] of [
    ['kind=month&year=2026&index=11', 'otchet-2026-11.pdf'],
    ['kind=quarter&year=2026&index=4', 'otchet-2026-kv4.pdf'],
    ['kind=year&year=2026', 'otchet-2026.pdf'],
    ['kind=all', 'otchet-vse-vremya.pdf'],
  ]) {
    await page.goto('/reports?' + query);
    await expect(page.getByRole('heading', { name: 'Итоги', exact: true })).toBeVisible();
    const report = await save(page, page.getByRole('button', { name: 'Скачать PDF отчёта' }));
    expect(report.download.suggestedFilename()).toBe(name);
    expectPdf(report.bytes);
  }

  // Пустой бланк — со страницы листов. Ответ придержан: второе нажатие, пока файл готовится, ничего не делает.
  await page.goto('/documents');
  const blankButton = page.getByRole('button', { name: 'Скачать пустой бланк (PDF)' });
  let release = (): void => {};
  const held = new Promise<void>((resolve) => {
    release = resolve;
  });
  await page.route('**/api/budget/blank/pdf', async (route) => {
    await held;
    await route.continue();
  });
  await tabTo(page, blankButton, 'Tab', 60);
  const before = asked.length;
  const downloads: Download[] = [];
  page.on('download', (download) => downloads.push(download));
  await page.keyboard.press('Enter');
  const busy = page.getByRole('button', { name: 'Готовлю файл…' });
  await expect(busy).toBeFocused();
  await page.keyboard.press('Enter');
  await page.keyboard.press('Space');
  release();
  await expect(page.getByText('Файл blank.pdf передан браузеру.')).toBeVisible();
  await expect.poll(() => downloads.length).toBe(1);
  expect(asked.slice(before)).toEqual(['/api/budget/blank/pdf']);
  expect(downloads[0].suggestedFilename()).toBe('blank.pdf');
  expectPdf(readFileSync(await downloads[0].path()));
  await page.unroute('**/api/budget/blank/pdf');

  expect(asked).toEqual([
    '/api/budget/documents/3/pdf',
    '/api/budget/documents/1/pdf',
    '/api/budget/digest/pdf?kind=month&year=2026&index=11',
    '/api/budget/digest/pdf?kind=quarter&year=2026&index=4',
    '/api/budget/digest/pdf?kind=year&year=2026',
    '/api/budget/digest/pdf?kind=all',
    '/api/budget/blank/pdf',
  ]);
  // Файл прошёл через память страницы: в хранилищах браузера ничего не осталось.
  await expectNothingStored(page);

  // Сессия закончилась (выход в другой вкладке): вместо файла — понятный отказ, фокус на месте.
  expect((await apiCall(page, 'POST', '/api/logout')).status).toBe(200);
  await blankButton.focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('.notice.error')).toHaveText('Нужно войти заново.');
  await expect(page.locator('.notice.error')).toHaveAttribute('role', 'alert');
  await expect(blankButton).toBeFocused();
  expect(downloads).toHaveLength(1);

  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

test('PDF чужого и несуществующего листа получить нельзя', async ({ page, request, browser }) => {
  test.setTimeout(120_000);
  await owner(page, request, 'pdf-a');
  await threeSheets(page);

  // Второй владелец в отдельном окне: у него один лист со своими названиями.
  const context = await browser.newContext();
  const other = await context.newPage();
  await owner(other, request, 'pdf-b');
  const budget = (await apiCall(other, 'GET', '/api/budget')).body;
  expect((await apiCall(other, 'PUT', '/api/budget/tree', {
    stateVersion: budget.stateVersion,
    mainEnvelopeId: 'rent',
    nodes: [{ id: 'rent', kind: 'envelope', name: 'Аренда', parentId: null, type: 'current', archived: false }],
  })).status).toBe(200);
  await commit(other, { type: 'initial', date: '2026-10-02', rows: [{ envelopeId: 'rent', cash: { status: 'confirmed' }, bank: { status: 'entered', amount: '77000' }, plus: '', transfer: '', withdrawals: [] }] });

  // Его лист № 1 — его собственный, а листов № 2 и № 3 для него нет, хотя у первого владельца они есть.
  await other.goto('/documents/1');
  await expect(other.getByRole('heading', { name: 'Лист № 1. Начальная ревизия от 02.10.2026' })).toBeVisible();
  const own = await save(other, other.getByRole('button', { name: 'Скачать PDF листа' }));
  expect(own.download.suggestedFilename()).toBe('list-1-2026-10-02.pdf');
  for (const number of [2, 3]) {
    const response = await other.request.get(`http://localhost:8080/api/budget/documents/${number}/pdf`, { headers: { Origin: 'http://localhost:3000' } });
    expect(response.status()).toBe(404);
    expect((await response.body()).subarray(0, 5).toString('latin1')).not.toBe('%PDF-');
  }
  await other.goto('/documents/3');
  await expect(other.locator('.notice.error')).toHaveText('Листа № 3 нет.');
  await expect(other.getByRole('button', { name: 'Скачать PDF листа' })).toHaveCount(0);

  // Гость: ни файла, ни страницы.
  const guest = await (await browser.newContext()).newPage();
  for (const path of ['/api/budget/documents/1/pdf', '/api/budget/digest/pdf?kind=all', '/api/budget/blank/pdf']) {
    const response = await guest.request.get('http://localhost:8080' + path, { headers: { Origin: 'http://localhost:3000' } });
    expect(response.status()).toBe(401);
    // Адрес набран прямо в строке браузера: тоже отказ, а не ошибка сервера.
    const direct = await guest.request.get('http://localhost:8080' + path, { headers: { Accept: 'text/html' } });
    expect(direct.status()).toBe(401);
  }
  await context.close();
});

test('страницы листа и отчёта печатаются из браузера без меню и кнопок', async ({ page, request, browserName }) => {
  test.setTimeout(120_000);
  await owner(page, request, 'print');
  await threeSheets(page);
  // Человек с тёмной темой: на бумаге всё равно чёрным по белому.
  await page.emulateMedia({ media: 'print', colorScheme: 'dark' });

  const colors = (): Promise<string[]> =>
    page.evaluate(() => {
      const style = getComputedStyle(document.body);
      const card = document.querySelector('.card');
      return [style.backgroundColor, style.color, card ? getComputedStyle(card).backgroundColor : ''];
    });

  await page.goto('/documents/3');
  await expect(page.getByRole('heading', { name: 'Лист № 3. Ревизия от 05.11.2026' })).toBeVisible();
  await expect(page.getByRole('cell', { name: /28 040,50/ }).first()).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Что сделать руками' })).toBeVisible();
  await expect(page.locator('.topbar')).toBeHidden();
  await expect(page.getByRole('button', { name: 'Скачать PDF листа' })).toBeHidden();
  await expect(page.getByRole('link', { name: 'Изменить лист' })).toBeHidden();
  await expect(page.getByRole('button', { name: 'Удалить лист' })).toBeHidden();
  await expect(page.getByRole('link', { name: 'Все листы' })).toBeHidden();
  const sheetColors = await colors();
  expect(sheetColors.slice(0, 2)).toEqual(['rgb(255, 255, 255)', 'rgb(0, 0, 0)']);
  // Таблица печатается целиком, а не обрезается по ширине прокрутки.
  expect(await page.locator('.scroll').first().evaluate((box) => getComputedStyle(box).overflowX)).toBe('visible');

  await page.goto('/reports?kind=month&year=2026&index=11');
  await expect(page.getByRole('heading', { name: 'Ноябрь 2026', exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Баланс периода' })).toBeVisible();
  await expect(page.getByText('точно 20 959,50').first()).toBeVisible();
  await expect(page.locator('.topbar')).toBeHidden();
  await expect(page.getByRole('navigation', { name: 'Вид периода' })).toBeHidden();
  await expect(page.getByRole('navigation', { name: 'Соседние периоды' })).toBeHidden();
  await expect(page.getByRole('button', { name: 'Скачать PDF отчёта' })).toBeHidden();
  expect((await colors()).slice(0, 2)).toEqual(['rgb(255, 255, 255)', 'rgb(0, 0, 0)']);

  if (browserName === 'chromium') {
    // Chromium умеет сохранить то, что ушло бы на принтер: печать действительно даёт страницы.
    const printed = await page.pdf({ format: 'A4' });
    expect(printed.subarray(0, 5).toString('latin1')).toBe('%PDF-');
    expect(printed.length).toBeGreaterThan(8_000);
  }

  // На экране всё по-прежнему: меню и кнопки на месте.
  await page.emulateMedia({ media: 'screen' });
  await expect(page.locator('.topbar')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Скачать PDF отчёта' })).toBeVisible();
});

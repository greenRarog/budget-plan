import { expect, test } from '@playwright/test';
import { commit, envelopes, initial, october } from './budget';
import { address, API, apiCall, expectNothingStored, login, mailLink, owner, PASSWORD, register, tabTo, watch } from './support';

const VERIFY_LINK = /http:\/\/localhost:8080\/api\/email\/verify\/\S+/;

test('удаление аккаунта с клавиатуры: данных и сессий нет, тот же адрес начинает с пустого бюджета', async ({ page, request, browser }) => {
  test.setTimeout(120_000);
  const seen = watch(page);
  const email = await owner(page, request, 'gone');
  const firstLink = await mailLink(request, email, VERIFY_LINK);
  await envelopes(page);
  await commit(page, initial());
  await commit(page, october());

  // Тот же владелец вошёл ещё и на втором устройстве.
  const phoneContext = await browser.newContext();
  const phone = await phoneContext.newPage();
  await login(phone, email);
  await expect(phone.getByRole('row', { name: /^Продукты/ }).first()).toBeVisible();

  await page.goto('/settings');
  const password = page.getByLabel('Пароль для подтверждения');
  const agree = page.getByRole('checkbox', { name: 'Я понимаю, что данные нельзя будет вернуть' });
  const button = page.getByRole('button', { name: 'Удалить аккаунт и данные' });
  let requests = 0;
  page.on('request', (sent) => {
    if (sent.method() === 'DELETE' && sent.url() === API + '/api/account') {
      requests++;
    }
  });

  // Без отметки удаление не начинается даже с верным паролем: на сервер ничего не уходит.
  await tabTo(page, password, 'Tab', 60);
  await page.keyboard.type(PASSWORD);
  await page.keyboard.press('Enter');
  await expect(page.getByText('Поставьте отметку, чтобы удалить аккаунт.')).toBeVisible();
  await expect(agree).toHaveAttribute('aria-invalid', 'true');
  expect(requests).toBe(0);

  // С отметкой, но с неверным паролем: отказ показан у поля, бюджет на месте.
  await page.keyboard.press('ControlOrMeta+a');
  await page.keyboard.type('not the current one');
  await page.keyboard.press('Tab');
  await expect(agree).toBeFocused();
  await page.keyboard.press('Space');
  await expect(page.getByText('Поставьте отметку, чтобы удалить аккаунт.')).toHaveCount(0);
  await page.keyboard.press('Tab');
  await expect(button).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.getByText('Текущий пароль указан неверно.')).toBeVisible();
  await expect(password).toHaveAttribute('aria-invalid', 'true');
  expect(requests).toBe(1);
  expect((await apiCall(page, 'GET', '/api/budget')).body.documents.count).toBe(2);

  // Верный пароль: аккаунт удалён, страница входа сообщает об этом.
  await tabTo(page, password, 'Shift+Tab');
  await page.keyboard.press('ControlOrMeta+a');
  await page.keyboard.type(PASSWORD);
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/login\?deleted=1$/);
  await expect(page.getByText('Аккаунт и все его данные удалены.')).toBeVisible();
  expect(requests).toBe(2);
  await expectNothingStored(page);

  // Сессии прекращены на обоих устройствах: ни данных, ни файлов.
  for (const path of ['/api/me', '/api/budget', '/api/budget/documents/2']) {
    expect((await apiCall(page, 'GET', path)).status).toBe(401);
    expect((await apiCall(phone, 'GET', path)).status).toBe(401);
  }
  const file = await phone.request.get(API + '/api/budget/documents/2/pdf', { headers: { Origin: 'http://localhost:3000' } });
  expect(file.status()).toBe(401);
  await phone.reload();
  await expect(phone).toHaveURL(/\/login$/);
  await phoneContext.close();

  // Прежний пароль и прежняя ссылка из письма больше ничего не открывают.
  await login(page, email);
  await expect(page.getByRole('alert').filter({ hasText: 'Неверный email или пароль.' })).toBeVisible();
  await page.goto(firstLink);
  await expect(page).toHaveURL(/\/login\?verified=expired$/);

  // Тот же адрес регистрируется заново и получает пустой бюджет.
  await request.delete('http://localhost:8025/api/v1/search', { params: { query: `to:${email}` } });
  await register(page, email);
  await expect(page.getByRole('heading', { name: 'Проверьте почту' })).toBeFocused();
  await page.goto(await mailLink(request, email, VERIFY_LINK));
  await expect(page).toHaveURL(/\/login\?verified=ok$/);
  await login(page, email);
  await expect(page.getByRole('heading', { name: 'Документов пока нет' })).toBeVisible();
  await expect(page.getByText('Начните с конвертов: заведите те же строки, что на вашем бумажном листе.')).toBeVisible();
  await expect(page.getByText('Продукты')).toHaveCount(0);
  const budget = (await apiCall(page, 'GET', '/api/budget')).body;
  expect(budget.tree).toEqual([]);
  expect(budget.documents.count).toBe(0);
  expect((await apiCall(page, 'GET', '/api/budget/documents/1')).status).toBe(404);
  await page.goto('/documents');
  await expect(page.getByText('Продукты')).toHaveCount(0);
  await expect(page.getByRole('link', { name: /^Лист № / })).toHaveCount(0);

  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

test('аккаунт без подтверждённого адреса можно удалить с клавиатуры', async ({ page, request }) => {
  const seen = watch(page);
  const email = address('unsure');
  await register(page, email);
  await expect(page.getByRole('heading', { name: 'Проверьте почту' })).toBeFocused();
  await login(page, email);
  await expect(page.getByRole('heading', { name: 'Подтвердите адрес' })).toBeVisible();

  // Форма удаления свёрнута: раскрывается клавишей Enter.
  const summary = page.getByText('Удалить аккаунт', { exact: true });
  await tabTo(page, summary);
  await page.keyboard.press('Enter');
  const password = page.getByLabel('Пароль для подтверждения');
  await tabTo(page, password);
  await page.keyboard.type(PASSWORD);
  await page.keyboard.press('Tab');
  await page.keyboard.press('Space');
  await page.keyboard.press('Tab');
  await expect(page.getByRole('button', { name: 'Удалить аккаунт и данные' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/login\?deleted=1$/);
  await expect(page.getByText('Аккаунт и все его данные удалены.')).toBeVisible();

  // Войти больше нельзя, ссылка из письма никого не подтверждает.
  await login(page, email);
  await expect(page.getByRole('alert').filter({ hasText: 'Неверный email или пароль.' })).toBeVisible();
  await page.goto(await mailLink(request, email, VERIFY_LINK));
  await expect(page).toHaveURL(/\/login\?verified=expired$/);

  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

import { expect, test } from '@playwright/test';
import { address, login, mailLink, owner, PASSWORD, register, tabTo, watch } from './support';

test('гость не видит бюджет, страницы защищены политикой содержимого', async ({ page }) => {
  const response = await page.goto('/');
  await expect(page).toHaveURL(/\/login$/);

  const policy = response!.headers()['content-security-policy'];
  expect(policy).toContain("frame-ancestors 'none'");
  expect(policy).toContain("connect-src 'self' http://localhost:8080");
  expect(policy).toMatch(/script-src 'self' 'nonce-[^']+' 'strict-dynamic'/);
  expect(policy).not.toContain('unsafe-inline');
  expect(policy).not.toContain('unsafe-eval');
  expect(response!.headers()['x-powered-by']).toBeUndefined();

  await page.goto('/settings');
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByRole('heading', { name: 'Настройки' })).toHaveCount(0);
});

test('регистрация, подтверждение, вход, настройки и выход — только с клавиатуры', async ({ page, request, context, browser }) => {
  const seen = watch(page);
  const email = address('owner');

  // Ошибка ввода показана у поля, фокус остаётся в форме.
  await register(page, email, 'short');
  await expect(page.getByText('Поле «Пароль» должно быть не короче 10 знаков.')).toBeVisible();
  await expect(page.getByLabel('Пароль')).toHaveAttribute('aria-invalid', 'true');
  await expect(page.getByLabel('Пароль')).toBeFocused();
  await page.keyboard.press('ControlOrMeta+a');
  await page.keyboard.type(PASSWORD);
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading', { name: 'Проверьте почту' })).toBeFocused();

  // До подтверждения адреса бюджет закрыт; письмо можно запросить ещё раз.
  await tabTo(page, page.getByRole('link', { name: 'Перейти ко входу' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByLabel('Email')).toBeFocused();
  await page.keyboard.type(email);
  await page.keyboard.press('Tab');
  await page.keyboard.type(PASSWORD);
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading', { name: 'Подтвердите адрес' })).toBeVisible();
  await tabTo(page, page.getByRole('button', { name: 'Отправить письмо ещё раз' }));
  await page.keyboard.press('Enter');
  await expect(page.getByText('Письмо отправлено, если адрес ещё не подтверждён.')).toBeVisible();

  // Ссылка из письма открывает бюджет: владелец уже вошёл, поэтому попадает сразу на главную.
  await page.goto(await mailLink(request, email, /http:\/\/localhost:8080\/api\/email\/verify\/\S+/));
  await expect(page).toHaveURL('/');
  await expect(page.getByRole('heading', { name: 'Документов пока нет' })).toBeVisible();
  await expect(page.getByText('5 000, 2 000, 1 000, 500, 200, 100 ₽')).toBeVisible();

  // Настройки: снять галочку пробелом, сохранить клавишей Enter.
  await tabTo(page, page.getByRole('link', { name: 'Настройки' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL('/settings');
  // По умолчанию банкомат выдаёт все шесть номиналов, включая 200 и 100 ₽.
  const atm = page.getByRole('group', { name: 'Купюры, которые выдаёт ваш банкомат' });
  await expect(atm.getByRole('checkbox')).toHaveCount(6);
  for (const name of ['5 000 ₽', '2 000 ₽', '1 000 ₽', '500 ₽', '200 ₽', '100 ₽']) {
    await expect(atm.getByRole('checkbox', { name, exact: true })).toBeChecked();
  }
  const note2000 = page.getByRole('checkbox', { name: '2 000 ₽' });
  await tabTo(page, note2000);
  await page.keyboard.press('Space');
  await expect(note2000).not.toBeChecked();
  await tabTo(page, page.getByRole('button', { name: 'Сохранить' }));
  await page.keyboard.press('Enter');
  await expect(page.getByText('Сохранено.')).toBeVisible();

  // После перезагрузки значение на месте: оно пришло с сервера, а не из памяти браузера.
  await page.reload();
  await expect(page.getByRole('checkbox', { name: '2 000 ₽' })).not.toBeChecked();
  await expect(page.getByRole('checkbox', { name: '5 000 ₽' })).toBeChecked();
  await expect(page.getByRole('checkbox', { name: '200 ₽', exact: true })).toBeChecked();
  await expect(page.getByRole('checkbox', { name: '100 ₽', exact: true })).toBeChecked();

  // Вторая вкладка с устаревшими данными не затирает изменение.
  const second = await context.newPage();
  await second.goto('/settings');
  await expect(second.getByRole('checkbox', { name: '2 000 ₽' })).not.toBeChecked();
  await page.getByRole('checkbox', { name: '1 000 ₽' }).focus();
  await page.keyboard.press('Space');
  await tabTo(page, page.getByRole('button', { name: 'Сохранить' }));
  await page.keyboard.press('Enter');
  await expect(page.getByText('Сохранено.')).toBeVisible();
  await second.getByRole('checkbox', { name: '500 ₽', exact: true }).focus();
  await second.keyboard.press('Space');
  await tabTo(second, second.getByRole('button', { name: 'Сохранить' }));
  await second.keyboard.press('Enter');
  // У страницы есть и служебная область объявлений, поэтому сообщение ищем по тексту среди срочных.
  await expect(
    second.getByRole('alert').filter({ hasText: 'Бюджет изменился в другой вкладке. Обновите страницу.' }),
  ).toBeVisible();
  await second.reload();
  await expect(second.getByRole('checkbox', { name: '1 000 ₽' })).not.toBeChecked();
  await expect(second.getByRole('checkbox', { name: '500 ₽', exact: true })).toBeChecked();
  await second.close();

  // Браузер ничего не хранит у себя, кроме двух cookie; cookie сессии скриптам недоступна.
  const stored = await page.evaluate(async () => ({
    local: localStorage.length,
    session: sessionStorage.length,
    databases: (await indexedDB.databases()).length,
    caches: (await caches.keys()).length,
    workers: (await navigator.serviceWorker.getRegistrations()).length,
    visibleCookies: document.cookie.split('; ').map((part) => part.split('=')[0]),
  }));
  expect(stored).toEqual({ local: 0, session: 0, databases: 0, caches: 0, workers: 0, visibleCookies: ['XSRF-TOKEN'] });
  const cookies = await context.cookies();
  expect(cookies.map((cookie) => cookie.name).sort()).toEqual(['XSRF-TOKEN', 'planovaia-ekonomika-session']);
  expect(cookies.find((cookie) => cookie.name.endsWith('-session'))).toMatchObject({ httpOnly: true, sameSite: 'Lax' });

  // Другой владелец в другом браузере видит только свои настройки.
  const otherContext = await browser.newContext();
  const other = await otherContext.newPage();
  await owner(other, request, 'other');
  await expect(other.getByText('5 000, 2 000, 1 000, 500, 200, 100 ₽')).toBeVisible();
  await otherContext.close();
  await page.goto('/');
  await expect(page.getByText('5 000, 500, 200, 100 ₽')).toBeVisible();

  // Выход с клавиатуры. Назад по истории данные не возвращает.
  await tabTo(page, page.getByRole('button', { name: 'Выйти' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/login$/);
  await page.goBack();
  await expect(page).toHaveURL(/\/login$/);
  await expect(page.getByText('5 000, 500, 200, 100 ₽')).toHaveCount(0);

  expect(seen.foreign, 'страница обращалась к посторонним адресам').toEqual([]);
  expect(seen.errors, 'ошибки на странице').toEqual([]);
});

test('восстановление и смена пароля: бюджет остаётся на месте', async ({ page, request }) => {
  const seen = watch(page);
  const email = await owner(page, request, 'reset');

  // Меняем настройку, чтобы потом убедиться, что она пережила смену пароля.
  await page.goto('/settings');
  await page.getByRole('checkbox', { name: '2 000 ₽' }).focus();
  await page.keyboard.press('Space');
  await tabTo(page, page.getByRole('button', { name: 'Сохранить' }));
  await page.keyboard.press('Enter');
  await expect(page.getByText('Сохранено.')).toBeVisible();
  // Кнопка выхода выше по странице: возвращаемся к ней клавишами Shift+Tab.
  await tabTo(page, page.getByRole('button', { name: 'Выйти' }), 'Shift+Tab');
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/login$/);

  // Забыли пароль: ответ одинаков для любого адреса.
  await tabTo(page, page.getByRole('link', { name: 'Забыли пароль?' }));
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/forgot-password$/);
  await expect(page.getByLabel('Email')).toBeFocused();
  await page.keyboard.type(email);
  await page.keyboard.press('Enter');
  await expect(page.getByText('Если адрес зарегистрирован, на него отправлена ссылка для смены пароля.')).toBeVisible();

  await page.goto(await mailLink(request, email, /http:\/\/localhost:3000\/reset-password\?\S+/));
  await expect(page.getByLabel('Новый пароль')).toBeFocused();
  await page.keyboard.type('brand new password');
  await page.keyboard.press('Enter');
  await expect(page.getByText('Пароль изменён. Войдите с новым паролем.')).toBeVisible();

  // Старый пароль больше не подходит, новый открывает тот же бюджет.
  await login(page, email);
  await expect(page.getByRole('alert').filter({ hasText: 'Неверный email или пароль.' })).toBeVisible();
  await login(page, email, 'brand new password');
  await expect(page.getByText('5 000, 1 000, 500, 200, 100 ₽')).toBeVisible();

  // Смена пароля из настроек требует текущий пароль.
  await page.goto('/settings');
  await page.getByLabel('Текущий пароль').focus();
  await page.keyboard.type('not the current one');
  await page.keyboard.press('Tab');
  await page.keyboard.type('third long password');
  await page.keyboard.press('Enter');
  await expect(page.getByText('Текущий пароль указан неверно.')).toBeVisible();
  await page.getByLabel('Текущий пароль').focus();
  await page.keyboard.press('ControlOrMeta+a');
  await page.keyboard.type('brand new password');
  await page.keyboard.press('Enter');
  await expect(page.getByText('Пароль изменён.', { exact: true })).toBeVisible();
  await page.reload();
  await expect(page.getByRole('checkbox', { name: '2 000 ₽' })).not.toBeChecked();

  expect(seen.foreign).toEqual([]);
  expect(seen.errors).toEqual([]);
});

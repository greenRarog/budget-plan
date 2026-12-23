/* eslint-disable @typescript-eslint/no-explicit-any */
import { expect, type APIRequestContext, type Locator, type Page } from '@playwright/test';

export const MAIL = 'http://localhost:8025';
export const API = 'http://localhost:8080';
export const PASSWORD = 'correct horse battery';

/** Вымышленный адрес, новый при каждом запуске. */
export function address(name: string): string {
  return `${name}-${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}@example.test`;
}

/** Ждёт письмо в почтовой заглушке и достаёт из него ссылку. */
export async function mailLink(request: APIRequestContext, to: string, pattern: RegExp): Promise<string> {
  for (let attempt = 0; attempt < 60; attempt++) {
    const found = await request.get(`${MAIL}/api/v1/search`, { params: { query: `to:${to}` } });
    for (const message of (await found.json()).messages as Array<{ ID: string }>) {
      const body = await (await request.get(`${MAIL}/api/v1/message/${message.ID}`)).json();
      const link = (body.Text as string).match(pattern);
      if (link) {
        return link[0].replace(/[).\]]+$/, '');
      }
    }
    await new Promise((resolve) => setTimeout(resolve, 250));
  }
  throw new Error(`Письмо не пришло: ${to}`);
}

/**
 * Доходит до элемента клавишей Tab (или Shift+Tab, если он выше по странице).
 * Падает, если с клавиатуры до него не добраться.
 */
export async function tabTo(page: Page, target: Locator, key: 'Tab' | 'Shift+Tab' = 'Tab', limit = 40): Promise<void> {
  for (let presses = 0; presses < limit; presses++) {
    if (await target.evaluate((element) => element === document.activeElement).catch(() => false)) {
      return;
    }
    await page.keyboard.press(key);
  }
  await expect(target, 'до элемента нельзя дойти клавишей Tab').toBeFocused();
}

/** Следит, чтобы страница не обращалась к посторонним адресам и не сыпала ошибками. */
export function watch(page: Page): { foreign: string[]; errors: string[] } {
  const seen = { foreign: [] as string[], errors: [] as string[] };
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (url.protocol !== 'data:' && !['localhost:3000', 'localhost:8080'].includes(url.host)) {
      seen.foreign.push(request.url());
    }
  });
  page.on('pageerror', (error) => seen.errors.push(String(error)));
  page.on('console', (message) => {
    // Отказ сервера гостю (401, 403, 409, 422) браузер сам пишет в консоль — это не ошибка страницы.
    if (message.type() === 'error' && !message.text().startsWith('Failed to load resource')) {
      seen.errors.push(message.text());
    }
  });
  return seen;
}

/** Регистрация с клавиатуры: фокус уже стоит в поле адреса. */
export async function register(page: Page, email: string, password = PASSWORD): Promise<void> {
  await page.goto('/register');
  await expect(page.getByLabel('Email')).toBeFocused();
  await page.keyboard.type(email);
  await page.keyboard.press('Tab');
  await page.keyboard.type(password);
  await page.keyboard.press('Enter');
}

export async function login(page: Page, email: string, password = PASSWORD): Promise<void> {
  await page.goto('/login');
  await expect(page.getByLabel('Email')).toBeFocused();
  await page.keyboard.type(email);
  await page.keyboard.press('Tab');
  await page.keyboard.type(password);
  await page.keyboard.press('Enter');
}

/** Новый владелец с подтверждённым адресом, вошедший в бюджет. */
export async function owner(page: Page, request: APIRequestContext, name: string): Promise<string> {
  const email = address(name);
  await register(page, email);
  await expect(page.getByRole('heading', { name: 'Проверьте почту' })).toBeFocused();
  await page.goto(await mailLink(request, email, /http:\/\/localhost:8080\/api\/email\/verify\/\S+/));
  await expect(page).toHaveURL(/\/login\?verified=ok$/);
  await expect(page.getByText('Адрес подтверждён. Войдите, чтобы открыть бюджет.')).toBeVisible();
  await login(page, email);
  await expect(page.getByRole('heading', { name: 'Бюджет', exact: true })).toBeVisible();
  return email;
}

/** Обращение к серверу бюджета от имени вошедшего владельца: только для подготовки данных теста. */
export async function apiCall(page: Page, method: string, path: string, data?: unknown): Promise<{ status: number; body: any }> {
  const cookies = await page.context().cookies(API);
  const token = decodeURIComponent(cookies.find((cookie) => cookie.name === 'XSRF-TOKEN')?.value ?? '');
  const response = await page.request.fetch(API + path, {
    method,
    data,
    headers: { Accept: 'application/json', Origin: 'http://localhost:3000', 'X-XSRF-TOKEN': token },
  });
  return { status: response.status(), body: await response.json().catch(() => null) };
}

/** Поле листа по названию конверта и столбцу. */
export function cell(page: Page, envelope: string, column: string): Locator {
  return page.getByRole('textbox', { name: `${envelope}: ${column}`, exact: true });
}

/** В хранилищах браузера нет ничего: ни сумм, ни названий, ни меток входа. */
export async function expectNothingStored(page: Page): Promise<void> {
  const stored = await page.evaluate(async () => ({
    local: window.localStorage.length,
    session: window.sessionStorage.length,
    databases: 'databases' in indexedDB ? (await indexedDB.databases()).length : 0,
    caches: 'caches' in window ? (await caches.keys()).length : 0,
  }));
  expect(stored).toEqual({ local: 0, session: 0, databases: 0, caches: 0 });
}

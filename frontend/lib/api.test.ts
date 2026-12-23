import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api, ApiError, API_URL, fetchPdf, fileName } from './api';

type Call = { url: string; init: RequestInit };

function json(status: number, body: unknown = {}): Response {
  return new Response(status === 204 ? null : JSON.stringify(body), { status });
}

describe('обращение к серверу', () => {
  let calls: Call[];
  let cookie: string;
  let queue: Array<Response | Error>;

  beforeEach(() => {
    calls = [];
    cookie = '';
    queue = [];
    vi.stubGlobal('document', {
      get cookie() {
        return cookie;
      },
    });
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init: RequestInit) => {
        calls.push({ url, init });
        if (url.endsWith('/sanctum/csrf-cookie')) {
          cookie = 'other=1; XSRF-TOKEN=token%3D' + calls.length;
          return json(204);
        }
        const next = queue.shift();
        if (next instanceof Error) {
          throw next;
        }
        return next ?? json(200, {});
      }),
    );
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  const header = (call: Call, name: string) => (call.init.headers as Record<string, string>)[name];

  it('чтение: с cookie, без кэша и без метки', async () => {
    queue.push(json(200, { email: 'a@example.test' }));

    await expect(api('GET', '/api/me')).resolves.toEqual({ email: 'a@example.test' });

    expect(calls).toHaveLength(1);
    expect(calls[0].url).toBe(API_URL + '/api/me');
    expect(calls[0].init.credentials).toBe('include');
    expect(calls[0].init.cache).toBe('no-store');
    expect(header(calls[0], 'X-XSRF-TOKEN')).toBeUndefined();
  });

  it('изменение: сначала получает метку и передаёт её раскодированной', async () => {
    await api('POST', '/api/login', { email: 'a@example.test' });

    expect(calls.map((c) => c.url)).toEqual([API_URL + '/sanctum/csrf-cookie', API_URL + '/api/login']);
    expect(header(calls[1], 'X-XSRF-TOKEN')).toBe('token=1');
    expect(header(calls[1], 'Content-Type')).toBe('application/json');
    expect(calls[1].init.body).toBe('{"email":"a@example.test"}');
  });

  it('имеющаяся метка не запрашивается заново', async () => {
    cookie = 'XSRF-TOKEN=ready';

    await api('PUT', '/api/budget/settings', {});

    expect(calls).toHaveLength(1);
    expect(header(calls[0], 'X-XSRF-TOKEN')).toBe('ready');
  });

  it('устаревшая метка: один повтор с новой меткой', async () => {
    cookie = 'XSRF-TOKEN=stale';
    queue.push(json(419, { message: 'CSRF token mismatch.' }), json(200, { ok: true }));

    await expect(api('POST', '/api/logout')).resolves.toEqual({ ok: true });

    expect(calls.map((c) => c.url)).toEqual([
      API_URL + '/api/logout',
      API_URL + '/sanctum/csrf-cookie',
      API_URL + '/api/logout',
    ]);
    expect(header(calls[2], 'X-XSRF-TOKEN')).toBe('token=2');
  });

  it('повтор только один', async () => {
    cookie = 'XSRF-TOKEN=stale';
    queue.push(json(419), json(419));

    await expect(api('POST', '/api/logout')).rejects.toMatchObject({ status: 419 });
    expect(calls).toHaveLength(3);
  });

  it('ошибки полей приходят вместе с первым сообщением', async () => {
    cookie = 'XSRF-TOKEN=ready';
    queue.push(json(422, { message: 'x', errors: { password: ['Слишком короткий пароль.'] } }));

    const error = await api('POST', '/api/register', {}).catch((e: unknown) => e);

    expect(error).toBeInstanceOf(ApiError);
    expect(error).toMatchObject({
      status: 422,
      message: 'Слишком короткий пароль.',
      fields: { password: ['Слишком короткий пароль.'] },
    });
  });

  it('конфликт вкладок и недоступность данных различаются по коду', async () => {
    cookie = 'XSRF-TOKEN=ready';
    queue.push(json(409, { code: 'state_conflict', message: 'Бюджет изменился в другой вкладке.' }), json(503, { code: 'keys_unavailable' }));

    await expect(api('PUT', '/api/budget/settings', {})).rejects.toMatchObject({
      status: 409,
      code: 'state_conflict',
      message: 'Бюджет изменился в другой вкладке.',
    });
    await expect(api('GET', '/api/budget')).rejects.toMatchObject({ status: 503, code: 'keys_unavailable' });
  });

  it('текст ответа сервера об ошибке не показывается как есть', async () => {
    queue.push(json(500, { message: 'SQLSTATE secret detail' }));

    const error = (await api('GET', '/api/budget').catch((e: unknown) => e)) as ApiError;

    expect(error.message).toBe('Ошибка сервера. Повторите позже.');
  });

  it('нет связи', async () => {
    queue.push(new TypeError('Failed to fetch'));

    await expect(api('GET', '/api/me')).rejects.toMatchObject({ status: 0 });
  });

  const pdf = (disposition: string | null, type = 'application/pdf'): Response => {
    const headers = new Headers({ 'Content-Type': type });
    if (disposition !== null) {
      headers.set('Content-Disposition', disposition);
    }
    return new Response('%PDF-1.7 вымышленный файл', { status: 200, headers });
  };

  it('PDF: запрос с cookie и без кэша, имя файла — из ответа сервера', async () => {
    queue.push(pdf('attachment; filename="list-3-2027-05-05.pdf"'));

    const file = await fetchPdf('/api/budget/documents/3/pdf', 'list-3.pdf');

    expect(file.name).toBe('list-3-2027-05-05.pdf');
    expect(await file.blob.text()).toContain('%PDF-1.7');
    expect(calls).toHaveLength(1);
    expect(calls[0].url).toBe(API_URL + '/api/budget/documents/3/pdf');
    expect(calls[0].init.method).toBe('GET');
    expect(calls[0].init.credentials).toBe('include');
    expect(calls[0].init.cache).toBe('no-store');
  });

  it('PDF: отказ сервера становится понятным сообщением, файла нет', async () => {
    queue.push(json(401), json(404), json(429), json(503, { code: 'keys_unavailable' }), json(422, { errors: { kind: ['Неверный период.'] } }));

    await expect(fetchPdf('/api/budget/blank/pdf', 'blank.pdf')).rejects.toMatchObject({ status: 401, message: 'Нужно войти заново.' });
    await expect(fetchPdf('/api/budget/documents/9/pdf', 'list-9.pdf')).rejects.toMatchObject({ status: 404, message: 'Не найдено.' });
    await expect(fetchPdf('/api/budget/blank/pdf', 'blank.pdf')).rejects.toMatchObject({ status: 429 });
    await expect(fetchPdf('/api/budget/blank/pdf', 'blank.pdf')).rejects.toMatchObject({ status: 503, code: 'keys_unavailable' });
    await expect(fetchPdf('/api/budget/digest/pdf?kind=week', 'otchet.pdf')).rejects.toMatchObject({ status: 422, message: 'Неверный период.' });
  });

  it('PDF: ответ другого вида не сохраняется как файл', async () => {
    queue.push(pdf('attachment; filename="blank.pdf"', 'text/html'), new TypeError('Failed to fetch'));

    await expect(fetchPdf('/api/budget/blank/pdf', 'blank.pdf')).rejects.toMatchObject({ message: 'Сервер прислал не PDF. Повторите позже.' });
    await expect(fetchPdf('/api/budget/blank/pdf', 'blank.pdf')).rejects.toMatchObject({ status: 0 });
  });

  it('имя файла принимается только простое', () => {
    expect(fileName('attachment; filename="otchet-2027-kv2.pdf"', 'otchet.pdf')).toBe('otchet-2027-kv2.pdf');
    expect(fileName('attachment; filename="blank.pdf"', 'x.pdf')).toBe('blank.pdf');
    // Нет заголовка, путь вместо имени, другое расширение, скрытый файл — берётся запасное имя.
    expect(fileName(null, 'list-3.pdf')).toBe('list-3.pdf');
    expect(fileName('attachment', 'list-3.pdf')).toBe('list-3.pdf');
    expect(fileName('attachment; filename="../../etc/passwd.pdf"', 'list-3.pdf')).toBe('list-3.pdf');
    expect(fileName('attachment; filename="report.exe"', 'list-3.pdf')).toBe('list-3.pdf');
    expect(fileName('attachment; filename=".hidden.pdf"', 'list-3.pdf')).toBe('list-3.pdf');
    expect(fileName('attachment; filename="отчёт.pdf"', 'list-3.pdf')).toBe('list-3.pdf');
  });
});

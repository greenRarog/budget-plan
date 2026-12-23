'use client';

import Link from 'next/link';
import { usePathname, useRouter } from 'next/navigation';
import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { api, ApiError, type Profile } from '@/lib/api';
import { DeleteAccount } from './DeleteAccount';
import { Notice } from './Notice';

const SECTIONS = [
  ['/', 'Бюджет'],
  ['/documents', 'Листы'],
  ['/reports', 'Отчёты'],
  ['/envelopes', 'Конверты'],
  ['/settings', 'Настройки'],
] as const;

function isCurrent(pathname: string, href: string): boolean {
  return href === '/' ? pathname === '/' : pathname === href || pathname.startsWith(href + '/');
}

type Session =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; profile: Profile };

/**
 * Рамка страниц бюджета: пускает только вошедшего владельца с подтверждённым адресом.
 * Это удобство интерфейса, а не защита: доступ к данным проверяет сервер бюджета.
 */
export function Account({ children, wide = false }: { children: ReactNode; wide?: boolean }) {
  const router = useRouter();
  const pathname = usePathname();
  const [session, setSession] = useState<Session>({ status: 'loading' });
  const [mail, setMail] = useState<{ busy: boolean; message: string | null; failed: boolean }>({
    busy: false,
    message: null,
    failed: false,
  });

  const load = useCallback(async () => {
    try {
      const profile = await api<Profile>('GET', '/api/me');
      setSession({ status: 'ready', profile });
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        router.replace('/login');
        return;
      }
      setSession({ status: 'error', message: error instanceof ApiError ? error.message : 'Не удалось открыть страницу.' });
    }
  }, [router]);

  useEffect(() => {
    // Данные приходят с сервера бюджета после открытия страницы.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  async function logout() {
    try {
      await api('POST', '/api/logout');
    } catch {
      // Сессия уже могла завершиться: на страницу входа уходим в любом случае.
    }
    router.replace('/login');
  }

  async function resend() {
    setMail({ busy: true, message: null, failed: false });
    try {
      const result = await api<{ message: string }>('POST', '/api/email/verification-notification');
      setMail({ busy: false, message: result.message, failed: false });
    } catch (error) {
      setMail({ busy: false, message: error instanceof ApiError ? error.message : 'Не удалось отправить письмо.', failed: true });
    }
  }

  if (session.status === 'loading') {
    return (
      <main className="page">
        <p className="muted" role="status">
          Загрузка…
        </p>
      </main>
    );
  }

  if (session.status === 'error') {
    return (
      <main className="page">
        <Notice kind="error">{session.message}</Notice>
        <button type="button" onClick={() => void load()}>
          Повторить
        </button>
      </main>
    );
  }

  const { profile } = session;

  return (
    <div className={wide ? 'page wide' : 'page'}>
      <header className="topbar">
        <nav aria-label="Разделы">
          {SECTIONS.map(([href, title]) => (
            <Link key={href} href={href} aria-current={isCurrent(pathname, href) ? 'page' : undefined}>
              {title}
            </Link>
          ))}
        </nav>
        <div className="session">
          <span className="who">{profile.email}</span>
          <button type="button" className="secondary" onClick={() => void logout()}>
            Выйти
          </button>
        </div>
      </header>
      <main>
        {profile.emailVerified ? (
          children
        ) : (
          <>
          <div className="card">
            <h1>Подтвердите адрес</h1>
            <p>
              Мы отправили письмо на {profile.email}. Перейдите по ссылке из письма — после этого бюджет откроется.
            </p>
            {mail.message ? <Notice kind={mail.failed ? 'error' : 'ok'}>{mail.message}</Notice> : null}
            <button type="button" onClick={() => void resend()} disabled={mail.busy}>
              Отправить письмо ещё раз
            </button>
          </div>
          {/* Передумавший владелец может удалить аккаунт, не подтверждая адрес. */}
          <details className="card">
            <summary>Удалить аккаунт</summary>
            <DeleteAccount embedded />
          </details>
          </>
        )}
      </main>
    </div>
  );
}

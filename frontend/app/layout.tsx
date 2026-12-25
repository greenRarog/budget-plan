import type { Metadata, Viewport } from 'next';
import Link from 'next/link';
import { connection } from 'next/server';
import './globals.css';

export const metadata: Metadata = {
  title: 'Плановая экономика',
  description: 'Семейный бюджет по конвертам',
  robots: { index: false, follow: false },
  referrer: 'no-referrer',
};

export const viewport: Viewport = {
  width: 'device-width',
  initialScale: 1,
};

// Лицензия AGPL требует давать пользователям сервиса исходный код той версии, которая у них работает.
// Тот, кто запускает изменённую версию, указывает здесь свой репозиторий.
const SOURCE_URL = process.env.NEXT_PUBLIC_SOURCE_URL || 'https://github.com/greenRarog/budget-plan';

export default async function RootLayout({ children }: { children: React.ReactNode }) {
  // Страница собирается на каждый запрос: так скрипты получают одноразовую метку политики содержимого.
  await connection();

  return (
    <html lang="ru">
      <body>
        {children}
        {/* Подвал устроен так же, как на остальных сайтах автора: название, строка о проекте, ссылка на автора. */}
        <footer className="project-footer no-print">
          <p className="footer-identity">
            <Link href="/">Плановая экономика</Link>
          </p>
          <p className="footer-note">
            Открытый код, лицензия AGPL-3.0.{' '}
            <a href={SOURCE_URL} rel="noreferrer noopener">
              Исходный код
            </a>
          </p>
          <a className="footer-author" href="https://konushenko.ru">
            konushenko.ru
          </a>
        </footer>
      </body>
    </html>
  );
}

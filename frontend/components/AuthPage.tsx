'use client';

import { useEffect, useRef, type ReactNode } from 'react';

/**
 * Общая рамка страниц входа. С announce заголовок получает фокус: так после отправки формы
 * человек с клавиатурой или экранным диктором сразу узнаёт о результате.
 */
export function AuthPage({ title, announce = false, children }: { title: string; announce?: boolean; children: ReactNode }) {
  const heading = useRef<HTMLHeadingElement>(null);

  useEffect(() => {
    if (announce) {
      heading.current?.focus();
    }
  }, [announce, title]);

  return (
    <main className="page-narrow">
      <p className="brand">Плановая экономика</p>
      <div className="card">
        <h1 ref={heading} tabIndex={-1}>
          {title}
        </h1>
        {children}
      </div>
    </main>
  );
}

import type { ReactNode } from 'react';

type Kind = 'ok' | 'error' | 'info';

/** Сообщение, которое читают и программы экранного доступа: ошибка — сразу, остальное — без прерывания. */
export function Notice({ kind = 'info', children }: { kind?: Kind; children: ReactNode }) {
  return (
    <div className={kind === 'info' ? 'notice' : `notice ${kind}`} role={kind === 'error' ? 'alert' : 'status'}>
      {children}
    </div>
  );
}

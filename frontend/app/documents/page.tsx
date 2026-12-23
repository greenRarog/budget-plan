'use client';

import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Suspense, useCallback, useEffect, useState } from 'react';
import { Account } from '@/components/Account';
import { Notice } from '@/components/Notice';
import { PdfButton } from '@/components/PdfButton';
import { api, ApiError, type HistoryItem } from '@/lib/api';
import { dateText, DOCUMENT_LABELS } from '@/lib/labels';
import { formatMoney } from '@/lib/money';

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; documents: HistoryItem[] };

function History() {
  const deleted = useSearchParams().get('deleted');
  const [state, setState] = useState<State>({ status: 'loading' });

  const load = useCallback(async () => {
    try {
      const { documents } = await api<{ documents: HistoryItem[] }>('GET', '/api/budget/documents');
      setState({ status: 'ready', documents: [...documents].reverse() });
    } catch (error) {
      setState({ status: 'error', message: error instanceof ApiError ? error.message : 'Не удалось загрузить листы.' });
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  return (
    <>
      <h1>Листы</h1>
      {deleted !== null && /^\d+$/.test(deleted) ? (
        <Notice kind="ok">Лист № {deleted} удалён. Остатки вернулись к состоянию до него.</Notice>
      ) : null}
      {state.status === 'loading' ? (
        <p className="muted" role="status">
          Загрузка…
        </p>
      ) : null}
      {state.status === 'error' ? (
        <>
          <Notice kind="error">{state.message}</Notice>
          <button type="button" onClick={() => void load()}>
            Повторить
          </button>
        </>
      ) : null}
      {state.status === 'ready' && state.documents.length === 0 ? (
        <div className="card">
          <p>Листов пока нет.</p>
          <p className="links first">
            <Link href="/">К бюджету</Link>
          </p>
          <PdfButton path="/api/budget/blank/pdf" fallback="blank.pdf">
            Скачать пустой бланк (PDF)
          </PdfButton>
        </div>
      ) : null}
      {state.status === 'ready' && state.documents.length > 0 ? (
        <div className="card">
          <p className="links first">
            <Link href="/documents/new?type=full">Полная раскладка</Link>
            <Link href="/documents/new?type=quick">Быстрое пополнение</Link>
            <Link href="/documents/new?type=revision">Ревизия</Link>
          </p>
          <PdfButton path="/api/budget/blank/pdf" fallback="blank.pdf">
            Скачать пустой бланк (PDF)
          </PdfButton>
          <div className="scroll">
            <table className="grid">
              <caption className="sr-only">Зафиксированные листы, от нового к старому</caption>
              <thead>
                <tr>
                  <th scope="col">Лист</th>
                  <th scope="col">Дата</th>
                  <th scope="col">Вид</th>
                  <th scope="col" className="num">Поступило, ₽</th>
                  <th scope="col" className="num">Изъято, ₽</th>
                </tr>
              </thead>
              <tbody>
                {state.documents.map((item) => (
                  <tr key={item.number}>
                    <th scope="row">
                      <Link href={`/documents/${item.number}`}>№ {item.number}</Link>
                      {item.isLast ? <small className="muted"> · последний, можно изменить</small> : null}
                    </th>
                    <td>{dateText(item.date)}</td>
                    <td>{DOCUMENT_LABELS[item.type]}</td>
                    <td className="num">{item.receipts === 0 ? '' : formatMoney(item.receipts)}</td>
                    <td className="num">{item.withdrawn === 0 ? '' : formatMoney(item.withdrawn)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      ) : null}
    </>
  );
}

export default function DocumentsPage() {
  return (
    <Account>
      <Suspense fallback={null}>
        <History />
      </Suspense>
    </Account>
  );
}

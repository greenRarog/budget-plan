'use client';

import Link from 'next/link';
import { useParams, useRouter, useSearchParams } from 'next/navigation';
import { Suspense, useCallback, useEffect, useRef, useState } from 'react';
import { Account } from '@/components/Account';
import { ActionList } from '@/components/ActionList';
import { DocumentFacts } from '@/components/DocumentFacts';
import { DocumentTable } from '@/components/DocumentTable';
import { Notice } from '@/components/Notice';
import { PdfButton } from '@/components/PdfButton';
import { api, ApiError, type BudgetSummary, type CommitResult, type StoredDocument } from '@/lib/api';
import { dateText, DOCUMENT_LABELS } from '@/lib/labels';
import { rubles } from '@/lib/money';
import { useForm } from '@/lib/useForm';

type State =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; stored: StoredDocument; stateVersion: number };

function Sheet() {
  const number = Number(useParams<{ number: string }>().number);
  const done = useSearchParams().get('done') === '1';
  const router = useRouter();
  const [state, setState] = useState<State>({ status: 'loading' });
  const [confirming, setConfirming] = useState(false);
  // Одна метка на всё удаление: повтор после потери связи не удалит лишнего.
  const [requestKey] = useState(() => crypto.randomUUID());
  const form = useForm();
  const heading = useRef<HTMLHeadingElement>(null);

  const load = useCallback(async () => {
    try {
      const [stored, budget] = await Promise.all([
        api<StoredDocument>('GET', `/api/budget/documents/${number}`),
        api<BudgetSummary>('GET', '/api/budget'),
      ]);
      setState({ status: 'ready', stored, stateVersion: budget.stateVersion });
    } catch (error) {
      const missing = error instanceof ApiError && error.status === 404;
      setState({ status: 'error', message: missing ? `Листа № ${number} нет.` : error instanceof ApiError ? error.message : 'Не удалось открыть лист.' });
    }
  }, [number]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const ready = state.status === 'ready';
  useEffect(() => {
    // После фиксации фокус встаёт на заголовок: с клавиатуры и на слух сразу понятно, что лист записан.
    if (ready && done) {
      heading.current?.focus();
    }
  }, [ready, done]);

  if (state.status === 'loading') {
    return (
      <p className="muted" role="status">
        Загрузка листа…
      </p>
    );
  }
  if (state.status === 'error') {
    return (
      <>
        <Notice kind="error">{state.message}</Notice>
        <p className="links">
          <Link href="/documents">Все листы</Link>
        </p>
      </>
    );
  }

  const { stored } = state;
  const document = stored.document;
  const names = new Map(stored.tree.map((node) => [node.id, node.name]));
  const name = (id: string): string => names.get(id) ?? 'конверт';

  async function remove() {
    const result = await form.submit(() =>
      api<CommitResult>('DELETE', `/api/budget/documents/${number}`, { stateVersion: (state as { stateVersion: number }).stateVersion, requestKey }),
    );
    if (result) {
      router.push(`/documents?deleted=${number}`);
    }
  }

  return (
    <>
      <h1 ref={heading} tabIndex={-1}>
        Лист № {stored.number}. {DOCUMENT_LABELS[document.type]} от {dateText(document.date)}
      </h1>
      {done ? <Notice kind="ok">Лист зафиксирован. Ниже — что сделать руками.</Notice> : null}
      <p className="muted">
        Записан {new Date(stored.committedAt).toLocaleString('ru-RU', { dateStyle: 'short', timeStyle: 'short' })}.
        {stored.isLast ? ' Это последний лист: его ещё можно изменить или удалить.' : ' Изменить его уже нельзя.'}
      </p>
      {document.note !== '' ? <p>{document.note}</p> : null}
      <PdfButton path={`/api/budget/documents/${stored.number}/pdf`} fallback={`list-${stored.number}.pdf`}>
        Скачать PDF листа
      </PdfButton>

      {document.receipts.length > 0 ? (
        <div className="card">
          <h2>Поступления</h2>
          <ul className="plain">
            {document.receipts.map((receipt, index) => (
              <li key={index}>
                {receipt.source} — {rubles(receipt.amount)}, {receipt.place === 'cash' ? 'наличными' : 'на карту'}
                {receipt.kind === 'storage_return' ? ', возврат из хранения' : ''}
                {receipt.place === 'bank' && !receipt.alreadyCredited ? ', ещё не пришло' : ''}
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      <div className="card">
        <h2>Лист</h2>
        <DocumentTable stored={stored} />
        <DocumentFacts document={document} />
      </div>

      <div className="card">
        <h2>Что сделать руками</h2>
        <ActionList plan={stored.plan} name={name} />
      </div>

      {stored.isLast ? (
        <div className="card">
          {form.error ? <Notice kind="error">{form.error}</Notice> : null}
          {confirming ? (
            <div role="group" aria-label="Подтверждение удаления">
              <p>Удалить лист № {stored.number}? Остатки вернутся к состоянию до него. Отменить удаление будет нельзя.</p>
              <div className="actions">
                <button type="button" className="secondary" autoFocus onClick={() => setConfirming(false)}>
                  Не удалять
                </button>
                <button type="button" className="danger" disabled={form.busy} onClick={() => void remove()}>
                  Да, удалить лист № {stored.number}
                </button>
              </div>
            </div>
          ) : (
            <div className="actions">
              <Link href={`/documents/${stored.number}/edit`}>Изменить лист</Link>
              <button type="button" className="secondary" onClick={() => setConfirming(true)}>
                Удалить лист
              </button>
            </div>
          )}
        </div>
      ) : null}
      <p className="links">
        <Link href="/documents">Все листы</Link>
        <Link href="/">К бюджету</Link>
      </p>
    </>
  );
}

export default function SheetPage() {
  return (
    <Account wide>
      <Suspense fallback={null}>
        <Sheet />
      </Suspense>
    </Account>
  );
}

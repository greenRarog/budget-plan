'use client';

import Link from 'next/link';
import { useParams } from 'next/navigation';
import { useCallback, useEffect, useState } from 'react';
import { Account } from '@/components/Account';
import { Notice } from '@/components/Notice';
import { SheetEditor } from '@/components/SheetEditor';
import { api, ApiError, type BudgetSummary, type StoredDocument } from '@/lib/api';
import { dropDraft, loadDraft } from '@/lib/draft';
import { sheetFromStored, type SheetState } from '@/lib/sheet';

type Loaded = { budget: BudgetSummary; sheet: SheetState; requestKey: string; restored: boolean; round: number };
type State =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'frozen' }
  | ({ status: 'ready' } & Loaded);

function EditSheet() {
  const number = Number(useParams<{ number: string }>().number);
  const [state, setState] = useState<State>({ status: 'loading' });

  const load = useCallback(
    async (fresh: boolean, round: number) => {
      try {
        const [budget, stored] = await Promise.all([
          api<BudgetSummary>('GET', '/api/budget'),
          api<StoredDocument>('GET', `/api/budget/documents/${number}`),
        ]);
        if (!stored.isLast) {
          setState({ status: 'frozen' });
          return;
        }
        if (fresh) {
          await dropDraft();
        }
        const draft = fresh ? null : await loadDraft();
        if (draft !== null && draft.target === number) {
          setState({ status: 'ready', budget, sheet: draft.sheet, requestKey: draft.requestKey, restored: true, round });
        } else {
          setState({ status: 'ready', budget, sheet: sheetFromStored(stored, budget), requestKey: crypto.randomUUID(), restored: false, round });
        }
      } catch (error) {
        setState({ status: 'error', message: error instanceof ApiError ? error.message : 'Не удалось открыть лист.' });
      }
    },
    [number],
  );

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load(false, 0);
  }, [load]);

  if (state.status === 'loading') {
    return (
      <p className="muted" role="status">
        Загрузка листа…
      </p>
    );
  }
  if (state.status === 'error') {
    return <Notice kind="error">{state.message}</Notice>;
  }
  if (state.status === 'frozen') {
    return (
      <div className="card">
        <h1>Лист № {number} изменить нельзя</h1>
        <p>Изменить можно только последний лист. После него уже зафиксирован следующий.</p>
        <p className="links first">
          <Link href={`/documents/${number}`}>Открыть лист</Link>
        </p>
      </div>
    );
  }
  return (
    <SheetEditor
      key={state.round}
      budget={state.budget}
      start={state.sheet}
      requestKey={state.requestKey}
      replaces={number}
      restored={state.restored}
      onRestart={() => void load(true, state.round + 1)}
    />
  );
}

export default function EditSheetPage() {
  return (
    <Account wide>
      <EditSheet />
    </Account>
  );
}

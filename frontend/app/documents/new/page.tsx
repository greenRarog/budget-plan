'use client';

import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Suspense, useCallback, useEffect, useState } from 'react';
import { Account } from '@/components/Account';
import { Notice } from '@/components/Notice';
import { SheetEditor } from '@/components/SheetEditor';
import { api, ApiError, type BudgetSummary, type DocumentType } from '@/lib/api';
import { dropDraft, loadDraft } from '@/lib/draft';
import { activeEnvelopes, newSheet, rebase, type SheetState } from '@/lib/sheet';

type Loaded = { budget: BudgetSummary; sheet: SheetState; requestKey: string; restored: boolean; round: number };
type State = { status: 'loading' } | { status: 'error'; message: string } | ({ status: 'ready' } & Loaded);

const TYPES: DocumentType[] = ['initial', 'full', 'quick', 'revision'];

function NewSheet() {
  const asked = useSearchParams().get('type');
  const [state, setState] = useState<State>({ status: 'loading' });

  const load = useCallback(
    async (fresh: boolean, round: number) => {
      try {
        const budget = await api<BudgetSummary>('GET', '/api/budget');
        // Первым документом может быть только начальная ревизия, позже она недоступна.
        const type: DocumentType =
          budget.documents.count === 0 ? 'initial' : TYPES.includes(asked as DocumentType) && asked !== 'initial' ? (asked as DocumentType) : 'full';
        if (fresh) {
          await dropDraft();
        }
        const draft = fresh ? null : await loadDraft();
        if (draft !== null && draft.target === 'new' && draft.sheet.type === type) {
          setState({ status: 'ready', budget, sheet: rebase(draft.sheet, budget), requestKey: draft.requestKey, restored: true, round });
        } else {
          setState({ status: 'ready', budget, sheet: newSheet(budget, type), requestKey: crypto.randomUUID(), restored: false, round });
        }
      } catch (error) {
        setState({ status: 'error', message: error instanceof ApiError ? error.message : 'Не удалось открыть лист.' });
      }
    },
    [asked],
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
    return (
      <>
        <Notice kind="error">{state.message}</Notice>
        <button type="button" onClick={() => void load(false, 0)}>
          Повторить
        </button>
      </>
    );
  }
  if (activeEnvelopes(state.budget).length === 0 || state.budget.mainEnvelopeId === null) {
    return (
      <div className="card">
        <h1>Сначала конверты</h1>
        <p>Лист состоит из конвертов. Заведите их и отметьте основной — тот, чья банковская часть и есть ваша карта.</p>
        <p className="links first">
          <Link href="/envelopes">Перейти к конвертам</Link>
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
      replaces={null}
      restored={state.restored}
      onRestart={() => void load(true, state.round + 1)}
    />
  );
}

export default function NewSheetPage() {
  return (
    <Account wide>
      <Suspense fallback={null}>
        <NewSheet />
      </Suspense>
    </Account>
  );
}

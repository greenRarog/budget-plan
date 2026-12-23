'use client';

import type { ReactNode } from 'react';
import type { BudgetSummary } from '@/lib/api';
import { useBudget } from '@/lib/useBudget';
import { Notice } from './Notice';

export type BudgetTools = { reload: () => Promise<void>; replace: (budget: BudgetSummary) => void };

/** Загружает бюджет и показывает содержимое, когда он готов. */
export function WithBudget({ children }: { children: (budget: BudgetSummary, tools: BudgetTools) => ReactNode }) {
  const { state, reload, replace } = useBudget();

  if (state.status === 'loading') {
    return (
      <p className="muted" role="status">
        Загрузка бюджета…
      </p>
    );
  }
  if (state.status === 'error') {
    return (
      <>
        <Notice kind="error">{state.message}</Notice>
        <button type="button" onClick={() => void reload()}>
          Повторить
        </button>
      </>
    );
  }
  return <>{children(state.budget, { reload, replace })}</>;
}

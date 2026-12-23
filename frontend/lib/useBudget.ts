'use client';

import { useCallback, useEffect, useState } from 'react';
import { api, ApiError, type BudgetSummary } from './api';

type State =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | { status: 'ready'; budget: BudgetSummary };

/** Загружает бюджет владельца. Копий в хранилищах браузера не остаётся. */
export function useBudget() {
  const [state, setState] = useState<State>({ status: 'loading' });

  const load = useCallback(async () => {
    try {
      setState({ status: 'ready', budget: await api<BudgetSummary>('GET', '/api/budget') });
    } catch (error) {
      setState({ status: 'error', message: error instanceof ApiError ? error.message : 'Не удалось загрузить бюджет.' });
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const replace = useCallback((budget: BudgetSummary) => setState({ status: 'ready', budget }), []);

  return { state, reload: load, replace };
}

'use client';

import Link from 'next/link';
import { useCallback, useEffect, useState } from 'react';
import { api, ApiError, type Dashboard as DashboardData } from '@/lib/api';
import { Notice } from './Notice';
import { SavingsChart } from './SavingsChart';
import { TypeBalances } from './TypeBalances';

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; data: DashboardData };

/** Сводка для главной страницы: деньги по видам и ход накоплений. */
export function Dashboard() {
  const [state, setState] = useState<State>({ status: 'loading' });

  const load = useCallback(async () => {
    try {
      setState({ status: 'ready', data: await api<DashboardData>('GET', '/api/budget/dashboard') });
    } catch (error) {
      setState({ status: 'error', message: error instanceof ApiError ? error.message : 'Не удалось загрузить сводку.' });
    }
  }, []);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  if (state.status === 'loading') {
    return (
      <p className="muted" role="status">
        Загрузка сводки…
      </p>
    );
  }
  if (state.status === 'error') {
    return (
      <div className="card">
        <Notice kind="error">{state.message}</Notice>
        <button type="button" onClick={() => void load()}>
          Повторить
        </button>
      </div>
    );
  }
  return (
    <>
      <div className="card">
        <h2>Деньги по видам</h2>
        <TypeBalances byType={state.data.byType} />
      </div>
      <div className="card">
        <h2>Накопления и резерв</h2>
        <SavingsChart timeline={state.data.timeline} />
        <p className="links">
          <Link href="/reports">Отчёт за этот месяц</Link>
        </p>
      </div>
    </>
  );
}

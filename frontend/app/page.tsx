'use client';

import Link from 'next/link';
import { Account } from '@/components/Account';
import { BalanceTable } from '@/components/BalanceTable';
import { Dashboard } from '@/components/Dashboard';
import { WithBudget } from '@/components/WithBudget';
import type { BudgetSummary } from '@/lib/api';
import { dateText } from '@/lib/labels';
import { activeEnvelopes } from '@/lib/sheet';

function NextStep({ budget }: { budget: BudgetSummary }) {
  const envelopes = activeEnvelopes(budget).length;

  if (budget.documents.count > 0) {
    return (
      <div className="card">
        <h2>Новый лист</h2>
        <p className="links first">
          <Link href="/documents/new?type=full">Полная раскладка</Link>
          <Link href="/documents/new?type=quick">Быстрое пополнение</Link>
          <Link href="/documents/new?type=revision">Ревизия</Link>
        </p>
        <p className="hint">
          Листов: {budget.documents.count}. Последний — от {dateText(budget.documents.lastDate ?? budget.today)}.{' '}
          <Link href={`/documents/${budget.documents.count}`}>Открыть</Link>
        </p>
      </div>
    );
  }
  return (
    <div className="card">
      <h2>Документов пока нет</h2>
      {envelopes === 0 ? (
        <>
          <p>Начните с конвертов: заведите те же строки, что на вашем бумажном листе.</p>
          <p className="links first">
            <Link href="/envelopes">Завести конверты</Link>
          </p>
        </>
      ) : (
        <>
          <p>
            Конвертов: {envelopes}. Теперь внесите, сколько в них лежит сейчас. Это начальная ревизия: в доход она не
            попадает.
          </p>
          <p className="links first">
            {budget.mainEnvelopeId === null ? (
              <Link href="/envelopes">Отметить основной конверт</Link>
            ) : (
              <Link href="/documents/new?type=initial">Внести начальные остатки</Link>
            )}
          </p>
        </>
      )}
    </div>
  );
}

function BudgetHome({ budget }: { budget: BudgetSummary }) {
  const { settings } = budget;

  return (
    <>
      <h1>Бюджет</h1>
      <NextStep budget={budget} />
      {budget.tree.length > 0 ? (
        <div className="card">
          <h2>Остатки</h2>
          <BalanceTable budget={budget} />
        </div>
      ) : null}
      {budget.documents.count > 0 ? <Dashboard /> : null}
      <div className="card">
        <h2>Настройки бюджета</h2>
        <dl className="facts">
          <dt>Часовой пояс</dt>
          <dd>{settings.timezone}</dd>
          <dt>Купюры банкомата</dt>
          <dd>{settings.atmDenominations.map((value) => value.toLocaleString('ru-RU')).join(', ')} ₽</dd>
        </dl>
        <p className="links">
          <Link href="/settings">Изменить</Link>
        </p>
      </div>
    </>
  );
}

export default function HomePage() {
  return (
    <Account>
      <WithBudget>{(budget) => <BudgetHome budget={budget} />}</WithBudget>
    </Account>
  );
}

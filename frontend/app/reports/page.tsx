'use client';

import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Suspense, useCallback, useEffect, useState } from 'react';
import { Account } from '@/components/Account';
import { Amount } from '@/components/Amount';
import { Notice } from '@/components/Notice';
import { PdfButton } from '@/components/PdfButton';
import { WithBudget } from '@/components/WithBudget';
import { api, ApiError, type BudgetSummary, type Digest } from '@/lib/api';
import { share } from '@/lib/chart';
import { dateText, DOCUMENT_LABELS, RECEIPT_LABELS, TYPE_LABELS, WITHDRAWAL_LABELS } from '@/lib/labels';
import { formatMoney, rubles, signed } from '@/lib/money';
import {
  dayText,
  hasEarlier,
  hasLater,
  PERIOD_KINDS,
  periodBounds,
  periodQuery,
  periodTitle,
  readPeriod,
  shiftPeriod,
  stretchText,
  switchKind,
  type PeriodRef,
} from '@/lib/period';

type State = { status: 'loading' } | { status: 'error'; message: string } | { status: 'ready'; digest: Digest; query: string };

function Tiles({ digest }: { digest: Digest }) {
  return (
    <dl className="tiles">
      <div className="tile">
        <dt>Доход</dt>
        <dd>{rubles(digest.income)}</dd>
      </div>
      <div className="tile">
        <dt>Выделено конвертам</dt>
        <dd>{rubles(digest.allocated)}</dd>
        {digest.storageReturns > 0 ? <dd className="note">из них {rubles(digest.storageReturns)} вернулось из хранения</dd> : null}
      </div>
      <div className="tile">
        <dt>Потрачено, оценка</dt>
        {digest.consumption.known ? (
          <dd>{rubles(digest.consumption.plan)}</dd>
        ) : (
          <dd className="unknown">нет данных</dd>
        )}
      </div>
      <div className="tile">
        <dt>Отложено</dt>
        <dd>{rubles(digest.saved)}</dd>
      </div>
    </dl>
  );
}

function Sources({ digest }: { digest: Digest }) {
  if (digest.sources.length === 0) {
    return <p className="muted">Поступлений не было.</p>;
  }
  return (
    <div className="scroll">
      <table className="grid">
        <caption className="sr-only">Поступления по источникам, ₽</caption>
        <thead>
          <tr>
            <th scope="col">Источник</th>
            <th scope="col">Что это</th>
            <th scope="col" className="num">Сумма</th>
          </tr>
        </thead>
        <tbody>
          {digest.sources.map((row) => (
            <tr key={row.kind + ':' + row.source}>
              <th scope="row">{row.source}</th>
              <td>{RECEIPT_LABELS[row.kind]}</td>
              <td className="num">{formatMoney(row.amount)}</td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row" colSpan={2}>Доход</th>
            <td className="num">{formatMoney(digest.income)}</td>
          </tr>
          {digest.storageReturns > 0 ? (
            <tr>
              <th scope="row" colSpan={2}>Возвраты из хранения, в доход не входят</th>
              <td className="num">{formatMoney(digest.storageReturns)}</td>
            </tr>
          ) : null}
        </tfoot>
      </table>
    </div>
  );
}

function Allocation({ digest }: { digest: Digest }) {
  const rows = digest.allocatedByEnvelope;
  if (rows.length === 0) {
    return <p className="muted">Конверты не пополнялись.</p>;
  }
  const top = Math.max(...rows.map((row) => row.amount));
  const released = rows.some((row) => row.amount < 0);

  return (
    <>
      <div className="scroll">
        <table className="grid">
          <caption className="sr-only">Выделено конвертам, ₽</caption>
          <thead>
            <tr>
              <th scope="col">Конверт</th>
              <th scope="col" className="num">Выделено</th>
              <th scope="col">
                <span className="sr-only">Сравнение</span>
              </th>
            </tr>
          </thead>
          <tbody>
            {rows.map((row) => (
              <tr key={row.envelopeId}>
                <th scope="row">
                  {row.path.length > 0 ? <span className="muted">{row.path.join(' / ')} / </span> : null}
                  {row.name ?? 'Удалённый конверт'}
                  {row.type ? <small className="muted"> · {TYPE_LABELS[row.type]}</small> : null}
                </th>
                <td className="num">{formatMoney(row.amount)}</td>
                <td className="meter-cell">
                  <span className="meter" aria-hidden="true">
                    <span style={{ width: `${share(row.amount, top)}%` }} />
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr>
              <th scope="row">Итого</th>
              <td className="num">{formatMoney(digest.allocated)}</td>
              <td />
            </tr>
          </tfoot>
        </table>
      </div>
      {released ? <p className="hint">Сумма с минусом — деньги, которые забрали из конверта и отдали другим.</p> : null}
    </>
  );
}

function Spending({ digest }: { digest: Digest }) {
  const { consumption } = digest;
  if (!consumption.known) {
    return (
      <Notice kind="info">
        Недостаточно данных. Расход считается между двумя пересчётами остатков: сколько было после одного листа и
        сколько оказалось на следующем. В этом периоде не закончился ни один такой отрезок.
      </Notice>
    );
  }
  const found = consumption.unaccountedInflow > 0;

  return (
    <>
      <div className="scroll">
        <table className="grid">
          <caption className="sr-only">Оценка потраченного по отрезкам между сверками, ₽</caption>
          <thead>
            <tr>
              <th scope="col">Отрезок</th>
              <th scope="col" className="num">Потрачено</th>
              {found ? <th scope="col" className="num">Неучтённый приход</th> : null}
            </tr>
          </thead>
          <tbody>
            {consumption.stretches.map((stretch) => (
              <tr key={stretch.from + stretch.to}>
                <th scope="row">
                  {stretchText(stretch.from, stretch.to)}
                  {stretch.skippedPlaces > 0 ? (
                    <small className="muted"> · не пересчитано мест: {stretch.skippedPlaces}</small>
                  ) : null}
                </th>
                <td className="num"><Amount plan={stretch.plan} exact={stretch.exact} /></td>
                {found ? (
                  <td className="num"><Amount plan={stretch.unaccountedInflow} exact={stretch.unaccountedInflowExact} dash /></td>
                ) : null}
              </tr>
            ))}
          </tbody>
          <tfoot>
            <tr>
              <th scope="row">Итого</th>
              <td className="num"><Amount plan={consumption.plan} exact={consumption.exact} /></td>
              {found ? (
                <td className="num"><Amount plan={consumption.unaccountedInflow} exact={consumption.unaccountedInflowExact} /></td>
              ) : null}
            </tr>
          </tfoot>
        </table>
      </div>
      <p className="hint">
        Расход известен только за отрезок целиком, по дням он не делится. Отрезок показан в том периоде, где он
        закончился.
        {found ? ' Неучтённый приход — денег оказалось больше, чем по учёту; в доход он не входит.' : ''}
        {consumption.stretches.some((stretch) => stretch.skippedPlaces > 0)
          ? ' Расход непересчитанных мест попадёт в следующий отрезок.'
          : ''}
      </p>
    </>
  );
}

function Withdrawals({ digest }: { digest: Digest }) {
  if (digest.purposes.length === 0) {
    return <p className="muted">Изъятий не было.</p>;
  }
  return (
    <div className="scroll">
      <table className="grid">
        <caption className="sr-only">Изъятия по назначениям, ₽</caption>
        <thead>
          <tr>
            <th scope="col">Назначение</th>
            <th scope="col">Вид</th>
            <th scope="col" className="num">Сумма</th>
          </tr>
        </thead>
        <tbody>
          {digest.purposes.map((row) => (
            <tr key={row.kind + ':' + row.purpose}>
              <th scope="row">{row.purpose}</th>
              <td>{WITHDRAWAL_LABELS[row.kind]}</td>
              <td className="num"><Amount plan={row.plan} exact={row.actual} /></td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row" colSpan={2}>На хранение</th>
            <td className="num">{formatMoney(digest.withdrawnToStorage)}</td>
          </tr>
          <tr>
            <th scope="row" colSpan={2}>На целевые расходы</th>
            <td className="num">{formatMoney(digest.withdrawnToTarget)}</td>
          </tr>
        </tfoot>
      </table>
    </div>
  );
}

function Saved({ digest }: { digest: Digest }) {
  const before = digest.opening?.saved.plan ?? 0;
  const after = digest.closing?.saved.plan ?? 0;
  return (
    <>
      <dl className="facts">
        <dt>Прирост накоплений и резерва</dt>
        <dd>{signed(digest.savedGrowth)}</dd>
        <dt>Изъято на хранение</dt>
        <dd>{signed(digest.withdrawnToStorage)}</dd>
        <dt>Возвращено из хранения</dt>
        <dd>{signed(-digest.storageReturns)}</dd>
        <dt>Отложено</dt>
        <dd>
          <strong>{rubles(digest.saved)}</strong>
        </dd>
      </dl>
      <p className="hint">
        В накоплениях и резерве было {rubles(before)}, стало {rubles(after)}. Начальные остатки приростом не считаются.
      </p>
    </>
  );
}

function Balance({ digest }: { digest: Digest }) {
  const withdrawn = digest.withdrawnToStorage + digest.withdrawnToTarget;
  return (
    <dl className="facts">
      <dt>Было на начало</dt>
      <dd>{digest.opening ? rubles(digest.opening.total.plan) : 'листов ещё не было'}</dd>
      {digest.initialBalance !== 0 ? (
        <>
          <dt>Начальные остатки</dt>
          <dd>{signed(digest.initialBalance)}</dd>
        </>
      ) : null}
      <dt>Пришло</dt>
      <dd>{signed(digest.allocated)}</dd>
      <dt>Изъято</dt>
      <dd>{signed(-withdrawn)}</dd>
      <dt>Потрачено, оценка</dt>
      <dd>{digest.consumption.known ? signed(-digest.consumption.plan) : 'нет данных'}</dd>
      {digest.consumption.unaccountedInflow !== 0 ? (
        <>
          <dt>Неучтённый приход</dt>
          <dd>{signed(digest.consumption.unaccountedInflow)}</dd>
        </>
      ) : null}
      <dt>Стало на конец</dt>
      <dd>
        {digest.closing ? (
          <>
            <strong>{rubles(digest.closing.total.plan)}</strong>
            {digest.closing.total.exact !== digest.closing.total.plan ? (
              <small className="exact"> точно {rubles(digest.closing.total.exact)}</small>
            ) : null}
          </>
        ) : (
          'листов ещё не было'
        )}
      </dd>
    </dl>
  );
}

function Sheets({ digest }: { digest: Digest }) {
  if (digest.documents.length === 0) {
    return <p className="muted">В этом периоде листов нет.</p>;
  }
  return (
    <ul className="plain">
      {digest.documents.map((document) => (
        <li key={document.number}>
          <Link href={`/documents/${document.number}`}>
            № {document.number}. {DOCUMENT_LABELS[document.type]} от {dateText(document.date)}
          </Link>
        </li>
      ))}
    </ul>
  );
}

function Report({ budget, period }: { budget: BudgetSummary; period: PeriodRef }) {
  const query = periodQuery(period);
  const [state, setState] = useState<State>({ status: 'loading' });

  const load = useCallback(async () => {
    try {
      setState({ status: 'ready', digest: await api<Digest>('GET', '/api/budget/digest?' + query), query });
    } catch (error) {
      setState({ status: 'error', message: error instanceof ApiError ? error.message : 'Не удалось загрузить отчёт.' });
    }
  }, [query]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load();
  }, [load]);

  const bounds = periodBounds(period);
  const first = state.status === 'ready' ? (state.digest.range?.first ?? null) : null;
  const earlier = hasEarlier(period, first) ? shiftPeriod(period, -1) : null;
  const later = hasLater(period, budget.today) ? shiftPeriod(period, 1) : null;
  // Пока грузится соседний период, прежние числа не показываются под новым заголовком.
  const digest = state.status === 'ready' && state.query === query ? state.digest : null;

  return (
    <>
      <h1>Отчёты</h1>
      <nav aria-label="Вид периода" className="tabs">
        {PERIOD_KINDS.map(({ kind, title }) => (
          <Link
            key={kind}
            href={'/reports?' + periodQuery(switchKind(period, kind, budget.today))}
            aria-current={kind === period.kind ? 'page' : undefined}
          >
            {title}
          </Link>
        ))}
      </nav>
      <div className="period">
        <h2 id="period-title">{periodTitle(period)}</h2>
        {bounds ? (
          <p className="muted">
            {dayText(bounds.from)} – {dayText(bounds.to, true)}
          </p>
        ) : null}
        {period.kind !== 'all' ? (
          <nav aria-label="Соседние периоды" className="links first">
            {earlier ? <Link href={'/reports?' + periodQuery(earlier)}>← {periodTitle(earlier)}</Link> : null}
            {later ? <Link href={'/reports?' + periodQuery(later)}>{periodTitle(later)} →</Link> : null}
          </nav>
        ) : null}
      </div>

      {state.status === 'error' ? (
        <>
          <Notice kind="error">{state.message}</Notice>
          <button type="button" onClick={() => void load()}>
            Повторить
          </button>
        </>
      ) : null}
      {state.status !== 'error' && digest === null ? (
        <p className="muted" role="status">
          Загрузка отчёта…
        </p>
      ) : null}

      {digest !== null && digest.range !== null ? (
        <PdfButton path={'/api/budget/digest/pdf?' + query} fallback="otchet.pdf">
          Скачать PDF отчёта
        </PdfButton>
      ) : null}

      {digest !== null && digest.range === null ? (
        <div className="card">
          <p>Листов пока нет. Отчёт появится после первого листа.</p>
          <p className="links first">
            <Link href="/">К бюджету</Link>
          </p>
        </div>
      ) : null}

      {digest !== null && digest.range !== null ? (
        <>
          <div className="card">
            <h3>Итоги</h3>
            <Tiles digest={digest} />
          </div>
          <div className="card">
            <h3>Откуда пришло</h3>
            <Sources digest={digest} />
          </div>
          <div className="card">
            <h3>Выделено конвертам</h3>
            <Allocation digest={digest} />
          </div>
          <div className="card">
            <h3>Потрачено, оценка</h3>
            <Spending digest={digest} />
          </div>
          <div className="card">
            <h3>Изъятия</h3>
            <Withdrawals digest={digest} />
          </div>
          <div className="card">
            <h3>Отложено</h3>
            <Saved digest={digest} />
          </div>
          <div className="card">
            <h3>Баланс периода</h3>
            <Balance digest={digest} />
          </div>
          <div className="card">
            <h3>Листы периода</h3>
            <Sheets digest={digest} />
          </div>
        </>
      ) : null}
    </>
  );
}

function Reports({ budget }: { budget: BudgetSummary }) {
  const params = useSearchParams();
  return <Report budget={budget} period={readPeriod(params, budget.today)} />;
}

export default function ReportsPage() {
  return (
    <Account>
      <Suspense fallback={null}>
        <WithBudget>{(budget) => <Reports budget={budget} />}</WithBudget>
      </Suspense>
    </Account>
  );
}

import type { BudgetSummary } from '@/lib/api';
import { TYPE_LABELS } from '@/lib/labels';
import { Amount } from './Amount';

/** Остатки по дереву конвертов. Группа показывает сумму своего содержимого, итог считает только конверты. */
export function BalanceTable({ budget }: { budget: BudgetSummary }) {
  const rows = budget.tree.filter((node) => !node.archived);
  const total = budget.total;

  return (
    <div className="scroll">
      <table className="grid">
        <caption className="sr-only">Остатки по конвертам, ₽</caption>
        <thead>
          <tr>
            <th scope="col">Конверт</th>
            <th scope="col" className="num">Наличные</th>
            <th scope="col" className="num">Банк</th>
            <th scope="col" className="num">Всего</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((node) => (
            <tr key={node.id} className={node.kind === 'group' ? 'group' : undefined}>
              <th scope="row" style={{ paddingLeft: `${0.6 + node.depth * 1.25}rem` }}>
                {node.name}
                {node.id === budget.mainEnvelopeId ? <small className="tag"> основной</small> : null}
                {node.type ? <small className="muted"> · {TYPE_LABELS[node.type]}</small> : null}
              </th>
              <td className="num"><Amount plan={node.totals.cashPlan} exact={node.totals.cashExact} dash /></td>
              <td className="num"><Amount plan={node.totals.bankPlan} exact={node.totals.bankExact} dash /></td>
              <td className="num">
                <Amount plan={node.totals.cashPlan + node.totals.bankPlan} exact={node.totals.cashExact + node.totals.bankExact} dash />
              </td>
            </tr>
          ))}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row">Итого</th>
            <td className="num"><Amount plan={total.cashPlan} exact={total.cashExact} /></td>
            <td className="num"><Amount plan={total.bankPlan} exact={total.bankExact} /></td>
            <td className="num"><Amount plan={total.cashPlan + total.bankPlan} exact={total.cashExact + total.bankExact} /></td>
          </tr>
        </tfoot>
      </table>
    </div>
  );
}

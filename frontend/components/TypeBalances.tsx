import type { TypeBalance } from '@/lib/api';
import { share } from '@/lib/chart';
import { TYPE_LABELS } from '@/lib/labels';
import { Amount } from './Amount';

/**
 * Деньги по видам конвертов и местам хранения. Полоска показывает долю вида в итоге бюджета;
 * точные числа стоят рядом, поэтому сама полоска — только подсказка для глаза.
 */
export function TypeBalances({ byType }: { byType: TypeBalance[] }) {
  const sum = (key: 'cashPlan' | 'cashExact' | 'bankPlan' | 'bankExact') =>
    byType.reduce((total, row) => total + row[key], 0);
  const total = sum('cashPlan') + sum('bankPlan');

  return (
    <div className="scroll">
      <table className="grid">
        <caption className="sr-only">Остатки по видам конвертов и местам хранения, ₽</caption>
        <thead>
          <tr>
            <th scope="col">Вид</th>
            <th scope="col" className="num">Наличные</th>
            <th scope="col" className="num">Банк</th>
            <th scope="col" className="num">Всего</th>
            <th scope="col" className="num">Доля</th>
          </tr>
        </thead>
        <tbody>
          {byType.map((row) => {
            const plan = row.cashPlan + row.bankPlan;
            const percent = share(plan, total);
            return (
              <tr key={row.type}>
                <th scope="row">
                  {TYPE_LABELS[row.type]}
                  <span className="meter" aria-hidden="true">
                    <span style={{ width: `${percent}%` }} />
                  </span>
                </th>
                <td className="num"><Amount plan={row.cashPlan} exact={row.cashExact} dash /></td>
                <td className="num"><Amount plan={row.bankPlan} exact={row.bankExact} dash /></td>
                <td className="num"><Amount plan={plan} exact={row.cashExact + row.bankExact} dash /></td>
                <td className="num">{Math.round(percent)}&nbsp;%</td>
              </tr>
            );
          })}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row">Итого</th>
            <td className="num"><Amount plan={sum('cashPlan')} exact={sum('cashExact')} /></td>
            <td className="num"><Amount plan={sum('bankPlan')} exact={sum('bankExact')} /></td>
            <td className="num"><Amount plan={total} exact={sum('cashExact') + sum('bankExact')} /></td>
            <td />
          </tr>
        </tfoot>
      </table>
    </div>
  );
}

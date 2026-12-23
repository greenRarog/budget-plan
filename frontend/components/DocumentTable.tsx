import type { ComputedPlace, StoredDocument } from '@/lib/api';
import { PLACE_LABELS, WITHDRAWAL_LABELS } from '@/lib/labels';
import { formatMoney, rubles } from '@/lib/money';
import { ordered } from '@/lib/tree';
import { Amount } from './Amount';

function Start({ place, show }: { place: ComputedPlace; show: boolean }) {
  if (!show) {
    return null;
  }
  return (
    <td className="num">
      <Amount plan={place.startPlan} exact={place.startExact} />
      {place.status === 'skipped' ? <small className="cell-note">не сверялся</small> : null}
      {place.status === 'entered' && place.differencePlan !== 0 ? (
        <small className="cell-note">по учёту {formatMoney(place.accounted.plan)}</small>
      ) : null}
    </td>
  );
}

/** Зафиксированный лист: названия и суммы такие, какими были в момент фиксации. */
export function DocumentTable({ stored }: { stored: StoredDocument }) {
  const document = stored.document;
  const balances = document.type !== 'quick';
  const movement = document.type !== 'initial';
  const rows = new Map(document.rows.map((row) => [row.envelopeId, row]));
  const parents = new Map(stored.tree.map((node) => [node.id, node.parentId]));
  // Группы показываются только те, в которых есть строки этого листа.
  const shown = new Set<string>();
  for (const row of document.rows) {
    for (let id: string | null | undefined = row.envelopeId; id; id = parents.get(id)) {
      shown.add(id);
    }
  }
  const lines = ordered(stored.tree).filter(({ node }) => shown.has(node.id));
  const width = 3 + (balances ? 2 : 0) + (movement ? 2 : 0) + (balances && movement ? 1 : 0);
  const withdrawals = document.rows.flatMap((row) => row.withdrawals.map((item) => ({ row, item })));
  const name = (id: string) => stored.tree.find((node) => node.id === id)?.name ?? 'конверт';

  return (
    <>
      <div className="scroll">
        <table className="grid sheet">
          <caption className="sr-only">Строки листа, ₽</caption>
          <thead>
            <tr>
              <th scope="col">Конверт</th>
              {balances ? <th scope="col" className="num">Остаток наличными</th> : null}
              {balances ? <th scope="col" className="num">Остаток в банке</th> : null}
              {movement ? <th scope="col" className="num">Плюс</th> : null}
              {balances && movement ? <th scope="col" className="num">Сумма</th> : null}
              {movement ? <th scope="col" className="num">Перенос в банк</th> : null}
              <th scope="col" className="num">Итого наличными</th>
              <th scope="col" className="num">Итого в банке</th>
            </tr>
          </thead>
          <tbody>
            {lines.map(({ node, depth }) => {
              const row = rows.get(node.id);
              if (row === undefined) {
                return (
                  <tr key={node.id} className="group">
                    <th scope="rowgroup" colSpan={width} style={{ paddingLeft: `${0.6 + depth * 1.25}rem` }}>
                      {node.name}
                    </th>
                  </tr>
                );
              }
              return (
                <tr key={node.id}>
                  <th scope="row" style={{ paddingLeft: `${0.6 + depth * 1.25}rem` }}>
                    {node.name}
                    {row.isMain ? <small className="tag"> основной</small> : null}
                    {row.note !== '' ? <small className="cell-note">{row.note}</small> : null}
                  </th>
                  <Start place={row.cash} show={balances} />
                  <Start place={row.bank} show={balances} />
                  {movement ? <td className="num">{row.plus === 0 ? '' : formatMoney(row.plus)}</td> : null}
                  {balances && movement ? <td className="num">{formatMoney(row.sum)}</td> : null}
                  {movement ? (
                    <td className="num">
                      {row.transfer === 0 ? '' : <Amount plan={row.transfer} exact={row.transferActual} />}
                    </td>
                  ) : null}
                  <td className="num"><Amount plan={row.cash.endPlan} exact={row.cash.endExact} /></td>
                  <td className="num"><Amount plan={row.bank.endPlan} exact={row.bank.endExact} /></td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      {withdrawals.length > 0 ? (
        <>
          <h3>Изъятия</h3>
          <ul className="plain">
            {withdrawals.map(({ row, item }, index) => (
              <li key={index}>
                «{name(row.envelopeId)}», {PLACE_LABELS[item.place]}: {rubles(item.plan)}
                {item.actual !== item.plan ? ` (на деле ${rubles(item.actual)})` : ''} — {item.purpose} ({WITHDRAWAL_LABELS[item.kind]})
              </li>
            ))}
          </ul>
        </>
      ) : null}
    </>
  );
}

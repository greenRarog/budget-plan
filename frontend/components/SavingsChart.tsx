import Link from 'next/link';
import type { TimelinePoint } from '@/lib/api';
import { compactRubles, niceCeiling, share } from '@/lib/chart';
import { dateText, DOCUMENT_LABELS } from '@/lib/labels';
import { rubles } from '@/lib/money';
import { dayText } from '@/lib/period';

const SHOWN = 12;

/**
 * Накопления и резерв после каждого листа. Один ряд — один цвет, подписан только последний столбец.
 * Все числа повторены в таблице под графиком: она же служит чтению с клавиатуры и экранному диктору.
 */
export function SavingsChart({ timeline }: { timeline: TimelinePoint[] }) {
  const points = timeline.slice(-SHOWN);
  const last = points[points.length - 1];

  // Один лист — это одно число, а не график.
  if (points.length < 2) {
    return last ? (
      <p>
        После листа от {dateText(last.date)} в накоплениях и резерве <strong>{rubles(last.saved.plan)}</strong>. График
        появится после второго листа.
      </p>
    ) : (
      <p className="muted">График появится после первых листов.</p>
    );
  }

  const top = niceCeiling(Math.max(...points.map((point) => point.saved.plan)));

  return (
    <figure className="chart">
      <div className="plot" aria-hidden="true">
        <div className="axis">
          <span>{compactRubles(top)}</span>
          <span>{compactRubles(top / 2)}</span>
          <span>0</span>
        </div>
        <div className="columns">
          {points.map((point, index) => (
            <div className="slot" key={point.number}>
              <div className="column">
                <div className="stack">
                  <span className="tip">
                    <strong>{rubles(point.saved.plan)}</strong>
                    <br />
                    {dateText(point.date)}, лист № {point.number}
                  </span>
                  {index === points.length - 1 ? <span className="cap">{rubles(point.saved.plan)}</span> : null}
                  <span className="bar" style={{ height: `${share(point.saved.plan, top)}%` }} />
                </div>
              </div>
              <span className="tick">{index === 0 || index === points.length - 1 ? dayText(point.date) : ''}</span>
            </div>
          ))}
        </div>
      </div>
      <details>
        <summary>Таблица{timeline.length > SHOWN ? `: последние ${SHOWN} листов из ${timeline.length}` : ''}</summary>
        <div className="scroll">
          <table className="grid">
            <caption className="sr-only">Накопления и резерв после каждого листа, ₽</caption>
            <thead>
              <tr>
                <th scope="col">Лист</th>
                <th scope="col">Дата</th>
                <th scope="col" className="num">Накопления и резерв</th>
                <th scope="col" className="num">Весь бюджет</th>
              </tr>
            </thead>
            <tbody>
              {points.map((point) => (
                <tr key={point.number}>
                  <th scope="row">
                    <Link href={`/documents/${point.number}`}>
                      № {point.number}. {DOCUMENT_LABELS[point.type]}
                    </Link>
                  </th>
                  <td className="nowrap">{dateText(point.date)}</td>
                  <td className="num">{rubles(point.saved.plan)}</td>
                  <td className="num">{rubles(point.total.plan)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </details>
    </figure>
  );
}

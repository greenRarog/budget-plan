import type { ComputedDocument } from '@/lib/api';
import { rubles } from '@/lib/money';

/** Итоги листа. Строки с нулём не показываются. */
export function DocumentFacts({ document }: { document: ComputedDocument }) {
  const totals = document.totals;
  const withdrawn = totals.withdrawnStoragePlan + totals.withdrawnTargetPlan;
  const reconciles = document.type !== 'quick';

  return (
    <dl className="facts">
      {document.type !== 'initial' ? (
        <>
          <dt>Поступило</dt>
          <dd>
            {rubles(totals.receipts)}
            {totals.storageReturns !== 0 ? `, из них возврат из хранения ${rubles(totals.storageReturns)}` : ''}
          </dd>
          <dt>Разложено</dt>
          <dd>{rubles(totals.distributed)}</dd>
        </>
      ) : (
        <>
          <dt>Начальные остатки</dt>
          <dd>{rubles(totals.initialBalance)}</dd>
        </>
      )}
      {reconciles ? (
        <>
          <dt>Сверено мест</dt>
          <dd>
            {totals.reconciledPlaces}
            {totals.skippedPlaces > 0 ? `, не сверялось ${totals.skippedPlaces}` : ''}
          </dd>
        </>
      ) : null}
      {totals.consumption !== 0 ? (
        <>
          <dt>Потрачено с прошлой сверки</dt>
          <dd>
            {rubles(totals.consumption)}
            {totals.consumptionExact !== totals.consumption ? ` (точно ${rubles(totals.consumptionExact)})` : ''}
          </dd>
        </>
      ) : null}
      {totals.unaccountedInflow !== 0 ? (
        <>
          <dt>Неучтённый приход</dt>
          <dd>{rubles(totals.unaccountedInflow)}</dd>
        </>
      ) : null}
      {withdrawn !== 0 ? (
        <>
          <dt>Изъято</dt>
          <dd>
            на хранение {rubles(totals.withdrawnStoragePlan)}, на целевой расход {rubles(totals.withdrawnTargetPlan)}
          </dd>
        </>
      ) : null}
    </dl>
  );
}

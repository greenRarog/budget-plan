import { formatMoney } from '@/lib/money';

/**
 * Сумма по плану. Если точный остаток отличается от округлённого, он показан рядом:
 * округление не должно прятать настоящие деньги.
 */
export function Amount({ plan, exact, dash = false }: { plan: number; exact?: number; dash?: boolean }) {
  if (dash && plan === 0 && (exact === undefined || exact === 0)) {
    return <span className="muted">—</span>;
  }
  return (
    <>
      {formatMoney(plan)}
      {exact !== undefined && exact !== plan ? <small className="exact"> точно {formatMoney(exact)}</small> : null}
    </>
  );
}

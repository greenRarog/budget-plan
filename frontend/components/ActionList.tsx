import type { ActionPlan } from '@/lib/api';
import { actionText, listedSteps, noStepsText, noteIssueText } from '@/lib/labels';

/**
 * Что сделать руками, по порядку: банкомат, размен, изъятия и остаток основного счёта.
 * Что положить в конверты и перевести на счета, видно из таблицы листа. Приложение само деньги не двигает.
 */
export function ActionList({ plan, name }: { plan: ActionPlan; name: (id: string) => string }) {
  const steps = listedSteps(plan.actions);
  return (
    <>
      {steps.length === 0 ? (
        <p className="muted">{noStepsText(plan.actions)}</p>
      ) : (
        <ol className="steps">
          {steps.map((action, index) => (
            <li key={index}>{actionText(action, name)}</li>
          ))}
        </ol>
      )}
      {plan.notes.issues.length > 0 ? (
        <ul className="remarks">
          {plan.notes.issues.map((issue, index) => (
            <li key={index}>{noteIssueText(issue, name)}</li>
          ))}
        </ul>
      ) : null}
    </>
  );
}

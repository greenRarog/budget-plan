import type { ActionPlan } from '@/lib/api';
import { actionText, noteIssueText } from '@/lib/labels';

/** Список действий: что сделать руками, по порядку. Приложение само деньги не двигает. */
export function ActionList({ plan, name }: { plan: ActionPlan; name: (id: string) => string }) {
  return (
    <>
      {plan.actions.length === 0 ? (
        <p className="muted">Руками делать ничего не нужно.</p>
      ) : (
        <ol className="steps">
          {plan.actions.map((action, index) => (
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

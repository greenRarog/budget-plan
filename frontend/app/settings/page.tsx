'use client';

import { useMemo, useState, type FormEvent } from 'react';
import { Account } from '@/components/Account';
import { DeleteAccount } from '@/components/DeleteAccount';
import { Field } from '@/components/Field';
import { Notice } from '@/components/Notice';
import { api, DENOMINATIONS, type BudgetSummary } from '@/lib/api';
import { useBudget } from '@/lib/useBudget';
import { useForm } from '@/lib/useForm';

function BudgetSettingsForm({ budget, onSaved }: { budget: BudgetSummary; onSaved: (budget: BudgetSummary) => void }) {
  const [timezone, setTimezone] = useState(budget.settings.timezone);
  const [notes, setNotes] = useState<number[]>(budget.settings.atmDenominations);
  const [saved, setSaved] = useState(false);
  const form = useForm();
  const zones = useMemo(() => {
    const known = Intl.supportedValuesOf('timeZone');
    return known.includes(budget.settings.timezone) ? known : [budget.settings.timezone, ...known];
  }, [budget.settings.timezone]);

  function toggle(value: number, checked: boolean) {
    setSaved(false);
    setNotes((current) => (checked ? [...current, value] : current.filter((item) => item !== value)));
  }

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    setSaved(false);
    const result = await form.submit(() =>
      api<BudgetSummary>('PUT', '/api/budget/settings', {
        stateVersion: budget.stateVersion,
        timezone,
        atmDenominations: notes,
      }),
    );
    if (result) {
      onSaved(result);
      setSaved(true);
    }
  }

  return (
    <form className="card" onSubmit={onSubmit} noValidate>
      <h2>Банкомат и время</h2>
      {saved ? <Notice kind="ok">Сохранено.</Notice> : null}
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      <fieldset>
        <legend className="legend">Купюры, которые выдаёт ваш банкомат</legend>
        <div className="checks">
          {DENOMINATIONS.map((value) => (
            <label key={value}>
              <input
                type="checkbox"
                name="atmDenominations"
                value={value}
                checked={notes.includes(value)}
                onChange={(event) => toggle(value, event.target.checked)}
              />
              {value.toLocaleString('ru-RU')} ₽
            </label>
          ))}
        </div>
        {form.fieldError('atmDenominations') ? (
          <p className="field-error" role="alert">{form.fieldError('atmDenominations')}</p>
        ) : (
          <p className="hint">По ним подбирается сумма снятия и раскладка по конвертам.</p>
        )}
      </fieldset>
      <div className="field">
        <label htmlFor="timezone">Часовой пояс</label>
        <select
          id="timezone"
          name="timezone"
          value={timezone}
          onChange={(event) => {
            setSaved(false);
            setTimezone(event.target.value);
          }}
        >
          {zones.map((zone) => (
            <option key={zone} value={zone}>
              {zone}
            </option>
          ))}
        </select>
        {form.fieldError('timezone') ? (
          <p className="field-error" role="alert">{form.fieldError('timezone')}</p>
        ) : (
          <p className="hint">По нему определяется «сегодня» для дат документов.</p>
        )}
      </div>
      <button type="submit" disabled={form.busy}>
        Сохранить
      </button>
    </form>
  );
}

function PasswordForm() {
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [saved, setSaved] = useState<string | null>(null);
  const form = useForm();

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    setSaved(null);
    const result = await form.submit(() =>
      api<{ message: string }>('PUT', '/api/password', { current_password: current, password: next }),
    );
    if (result) {
      setSaved(result.message);
      setCurrent('');
      setNext('');
    }
  }

  return (
    <form className="card" onSubmit={onSubmit} noValidate>
      <h2>Пароль</h2>
      {saved ? <Notice kind="ok">{saved}</Notice> : null}
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      <Field
        label="Текущий пароль"
        name="current_password"
        type="password"
        value={current}
        onChange={setCurrent}
        error={form.fieldError('current_password')}
        autoComplete="current-password"
        required
      />
      <Field
        label="Новый пароль"
        name="password"
        type="password"
        value={next}
        onChange={setNext}
        error={form.fieldError('password')}
        hint="Не короче 10 знаков. Сессии на других устройствах будут завершены."
        autoComplete="new-password"
        minLength={10}
        required
      />
      <button type="submit" disabled={form.busy}>
        Сменить пароль
      </button>
    </form>
  );
}

function Settings() {
  const { state, reload, replace } = useBudget();

  return (
    <>
      <h1>Настройки</h1>
      {state.status === 'loading' ? (
        <p className="muted" role="status">
          Загрузка…
        </p>
      ) : null}
      {state.status === 'error' ? (
        <>
          <Notice kind="error">{state.message}</Notice>
          <p>
            <button type="button" onClick={() => void reload()}>
              Повторить
            </button>
          </p>
        </>
      ) : null}
      {state.status === 'ready' ? (
        <BudgetSettingsForm budget={state.budget} onSaved={replace} />
      ) : null}
      <PasswordForm />
      <DeleteAccount />
    </>
  );
}

export default function SettingsPage() {
  return (
    <Account>
      <Settings />
    </Account>
  );
}

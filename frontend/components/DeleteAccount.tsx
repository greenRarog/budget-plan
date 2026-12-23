'use client';

import { useRouter } from 'next/navigation';
import { useState, type FormEvent } from 'react';
import { api } from '@/lib/api';
import { useForm } from '@/lib/useForm';
import { Field } from './Field';
import { Notice } from './Notice';

/**
 * Удаление аккаунта самим владельцем. Сервер требует пароль, а форма — ещё и явную отметку:
 * удаление необратимо, случайного нажатия быть не должно.
 */
export function DeleteAccount({ embedded = false }: { embedded?: boolean }) {
  const router = useRouter();
  const [password, setPassword] = useState('');
  const [agreed, setAgreed] = useState(false);
  const [missing, setMissing] = useState(false);
  const form = useForm();

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    if (!agreed) {
      setMissing(true);
      return;
    }
    setMissing(false);
    const result = await form.submit(() =>
      api<{ message: string }>('DELETE', '/api/account', { current_password: password }),
    );
    if (result) {
      router.replace('/login?deleted=1');
    }
  }

  return (
    <form className={embedded ? undefined : 'card'} onSubmit={onSubmit} noValidate>
      {embedded ? null : <h2>Удаление аккаунта</h2>}
      <p>
        Аккаунт, конверты, все листы и отчёты удаляются сразу и навсегда. Вернуть их не сможет никто, в том числе мы.
        Если листы ещё нужны, сначала скачайте их в PDF.
      </p>
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      <Field
        label="Пароль для подтверждения"
        name="delete_password"
        type="password"
        value={password}
        onChange={setPassword}
        error={form.fieldError('current_password')}
        autoComplete="current-password"
        required
      />
      <div className="field checks">
        <label>
          <input
            type="checkbox"
            name="delete_agreed"
            checked={agreed}
            aria-invalid={missing ? true : undefined}
            aria-describedby={missing ? 'delete_agreed-error' : undefined}
            onChange={(event) => {
              setAgreed(event.target.checked);
              setMissing(false);
            }}
          />
          Я понимаю, что данные нельзя будет вернуть
        </label>
        {missing ? (
          <p className="field-error" id="delete_agreed-error" role="alert">
            Поставьте отметку, чтобы удалить аккаунт.
          </p>
        ) : null}
      </div>
      <button type="submit" className="danger" disabled={form.busy}>
        Удалить аккаунт и данные
      </button>
    </form>
  );
}

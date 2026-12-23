'use client';

import Link from 'next/link';
import { useSearchParams } from 'next/navigation';
import { Suspense, useState, type FormEvent } from 'react';
import { AuthPage } from '@/components/AuthPage';
import { Field } from '@/components/Field';
import { Notice } from '@/components/Notice';
import { api } from '@/lib/api';
import { useForm } from '@/lib/useForm';

function ResetForm() {
  const params = useSearchParams();
  const token = params.get('token') ?? '';
  const email = params.get('email') ?? '';
  const [password, setPassword] = useState('');
  const [done, setDone] = useState<string | null>(null);
  const form = useForm();

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    const result = await form.submit(() =>
      api<{ message: string }>('POST', '/api/reset-password', { token, email, password }),
    );
    if (result) {
      setDone(result.message);
    }
  }

  if (!token || !email) {
    return (
      <AuthPage title="Новый пароль">
        <Notice kind="error">Ссылка неполная. Запросите новую.</Notice>
        <p className="links">
          <Link href="/forgot-password">Запросить ссылку</Link>
        </p>
      </AuthPage>
    );
  }

  return (
    <AuthPage title="Новый пароль">
      {done ? <Notice kind="ok">{done}</Notice> : null}
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      {form.fieldError('token') ? <Notice kind="error">{form.fieldError('token')}</Notice> : null}
      {form.fieldError('email') ? <Notice kind="error">{form.fieldError('email')}</Notice> : null}
      {done ? null : (
        <form onSubmit={onSubmit} noValidate>
          <p className="muted">Аккаунт: {email}</p>
          <Field
            label="Новый пароль"
            name="password"
            type="password"
            value={password}
            onChange={setPassword}
            error={form.fieldError('password')}
            hint="Не короче 10 знаков. Все открытые сессии будут завершены."
            autoComplete="new-password"
            minLength={10}
            autoFocus
            required
          />
          <button type="submit" disabled={form.busy}>
            Сохранить пароль
          </button>
        </form>
      )}
      <p className="links">
        <Link href="/login">Перейти ко входу</Link>
      </p>
    </AuthPage>
  );
}

export default function ResetPasswordPage() {
  return (
    <Suspense>
      <ResetForm />
    </Suspense>
  );
}

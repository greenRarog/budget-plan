'use client';

import Link from 'next/link';
import { useState, type FormEvent } from 'react';
import { AuthPage } from '@/components/AuthPage';
import { Field } from '@/components/Field';
import { Notice } from '@/components/Notice';
import { api } from '@/lib/api';
import { useForm } from '@/lib/useForm';

export default function ForgotPasswordPage() {
  const [email, setEmail] = useState('');
  const [done, setDone] = useState<string | null>(null);
  const form = useForm();

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    const result = await form.submit(() => api<{ message: string }>('POST', '/api/forgot-password', { email }));
    if (result) {
      setDone(result.message);
    }
  }

  return (
    <AuthPage title="Восстановление пароля">
      {done ? <Notice kind="ok">{done}</Notice> : null}
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      {done ? null : (
        <form onSubmit={onSubmit} noValidate>
          <Field
            label="Email"
            name="email"
            type="email"
            value={email}
            onChange={setEmail}
            error={form.fieldError('email')}
            hint="Данные бюджета от пароля не зависят: после смены пароля они останутся на месте."
            autoComplete="email"
            autoFocus
            required
          />
          <button type="submit" disabled={form.busy}>
            Прислать ссылку
          </button>
        </form>
      )}
      <p className="links">
        <Link href="/login">Вернуться ко входу</Link>
      </p>
    </AuthPage>
  );
}

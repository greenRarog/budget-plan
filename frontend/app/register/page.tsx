'use client';

import Link from 'next/link';
import { useState, type FormEvent } from 'react';
import { AuthPage } from '@/components/AuthPage';
import { Field } from '@/components/Field';
import { Notice } from '@/components/Notice';
import { api } from '@/lib/api';
import { useForm } from '@/lib/useForm';

export default function RegisterPage() {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [done, setDone] = useState<string | null>(null);
  const form = useForm();

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    const result = await form.submit(() => api<{ message: string }>('POST', '/api/register', { email, password }));
    if (result) {
      setDone(result.message);
    }
  }

  if (done) {
    return (
      <AuthPage title="Проверьте почту" announce>
        <Notice kind="ok">{done}</Notice>
        <p>Откройте письмо и перейдите по ссылке — после этого можно войти. Ссылка действует один час.</p>
        <p className="links">
          <Link href="/login">Перейти ко входу</Link>
        </p>
      </AuthPage>
    );
  }

  return (
    <AuthPage title="Регистрация">
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      <form onSubmit={onSubmit} noValidate>
        <Field
          label="Email"
          name="email"
          type="email"
          value={email}
          onChange={setEmail}
          error={form.fieldError('email')}
          hint="Нужен только для входа и восстановления пароля."
          autoComplete="email"
          autoFocus
          required
        />
        <Field
          label="Пароль"
          name="password"
          type="password"
          value={password}
          onChange={setPassword}
          error={form.fieldError('password')}
          hint="Не короче 10 знаков."
          autoComplete="new-password"
          minLength={10}
          required
        />
        <button type="submit" disabled={form.busy}>
          Зарегистрироваться
        </button>
      </form>
      <p className="links">
        <Link href="/login">Уже есть аккаунт</Link>
      </p>
    </AuthPage>
  );
}

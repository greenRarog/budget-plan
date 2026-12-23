'use client';

import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { Suspense, useEffect, useState, type FormEvent } from 'react';
import { AuthPage } from '@/components/AuthPage';
import { Field } from '@/components/Field';
import { Notice } from '@/components/Notice';
import { api, type Profile } from '@/lib/api';
import { useForm } from '@/lib/useForm';

const VERIFIED: Record<string, { kind: 'ok' | 'error'; text: string }> = {
  ok: { kind: 'ok', text: 'Адрес подтверждён. Войдите, чтобы открыть бюджет.' },
  expired: { kind: 'error', text: 'Ссылка недействительна или устарела. Войдите и запросите письмо ещё раз.' },
  retry: { kind: 'error', text: 'Не удалось подготовить бюджет. Откройте ссылку из письма ещё раз чуть позже.' },
};

function LoginForm() {
  const router = useRouter();
  const params = useSearchParams();
  const verified = VERIFIED[params.get('verified') ?? ''];
  const deleted = params.get('deleted') === '1';
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const form = useForm();

  useEffect(() => {
    // Уже вошедшего владельца (например, после перехода по ссылке из письма) сразу ведём к бюджету.
    let active = true;
    api<Profile>('GET', '/api/me').then(
      () => {
        if (active) {
          router.replace('/');
        }
      },
      () => undefined,
    );
    return () => {
      active = false;
    };
  }, [router]);

  async function onSubmit(event: FormEvent) {
    event.preventDefault();
    const profile = await form.submit(() => api<Profile>('POST', '/api/login', { email, password }));
    if (profile) {
      router.replace('/');
    }
  }

  return (
    <AuthPage title="Вход">
      {verified ? <Notice kind={verified.kind}>{verified.text}</Notice> : null}
      {deleted ? <Notice kind="ok">Аккаунт и все его данные удалены.</Notice> : null}
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      <form onSubmit={onSubmit} noValidate>
        <Field
          label="Email"
          name="email"
          type="email"
          value={email}
          onChange={setEmail}
          error={form.fieldError('email')}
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
          autoComplete="current-password"
          required
        />
        <button type="submit" disabled={form.busy}>
          Войти
        </button>
      </form>
      <p className="links">
        <Link href="/register">Регистрация</Link>
        <Link href="/forgot-password">Забыли пароль?</Link>
      </p>
    </AuthPage>
  );
}

export default function LoginPage() {
  return (
    <Suspense>
      <LoginForm />
    </Suspense>
  );
}

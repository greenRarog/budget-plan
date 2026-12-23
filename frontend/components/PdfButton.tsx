'use client';

import { useRef, useState, type ReactNode } from 'react';
import { ApiError, fetchPdf, saveFile } from '@/lib/api';
import { Notice } from './Notice';

/**
 * Кнопка «Скачать PDF». Файл собирает сервер по запросу; кому его передать, решает владелец.
 * Пока файл готовится, кнопка остаётся в фокусе и повторное нажатие ничего не делает.
 */
export function PdfButton({ path, fallback, children }: { path: string; fallback: string; children: ReactNode }) {
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const running = useRef(false);

  async function save() {
    if (running.current) {
      return;
    }
    running.current = true;
    setBusy(true);
    setSaved(null);
    setError(null);
    try {
      const file = await fetchPdf(path, fallback);
      saveFile(file.blob, file.name);
      setSaved(file.name);
    } catch (problem) {
      setError(problem instanceof ApiError ? problem.message : 'Не удалось получить файл.');
    } finally {
      running.current = false;
      setBusy(false);
    }
  }

  return (
    <div className="pdf no-print">
      <button type="button" className="secondary" aria-disabled={busy} onClick={() => void save()}>
        {busy ? 'Готовлю файл…' : children}
      </button>
      {saved !== null ? (
        <span className="muted" role="status">
          Файл {saved} передан браузеру.
        </span>
      ) : null}
      {error !== null ? <Notice kind="error">{error}</Notice> : null}
    </div>
  );
}

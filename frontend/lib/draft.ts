import { api } from './api';
import type { DraftRecord } from '@/components/SheetEditor';

/** Читает незаконченный лист. Непонятная запись считается отсутствующей. */
export async function loadDraft(): Promise<DraftRecord | null> {
  const { draft } = await api<{ draft: unknown }>('GET', '/api/budget/draft');
  if (typeof draft !== 'object' || draft === null) {
    return null;
  }
  const record = draft as Partial<DraftRecord>;
  const sheet = record.sheet;
  const known =
    (record.target === 'new' || typeof record.target === 'number') &&
    typeof record.requestKey === 'string' &&
    typeof sheet === 'object' &&
    sheet !== null &&
    Array.isArray(sheet.rows) &&
    Array.isArray(sheet.receipts) &&
    Array.isArray(sheet.withdrawals) &&
    Array.isArray(sheet.atmDenominations) &&
    typeof sheet.released === 'object';
  return known ? (record as DraftRecord) : null;
}

export async function dropDraft(): Promise<void> {
  await api('DELETE', '/api/budget/draft');
}

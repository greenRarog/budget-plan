import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { NoteCounts, PeriodKind, PlanAction } from './api';
import {
  actionText,
  dateText,
  DOCUMENT_LABELS,
  noteIssueText,
  notesText,
  PLACE_LABELS,
  RECEIPT_LABELS,
  TYPE_LABELS,
  WITHDRAWAL_LABELS,
} from './labels';
import { formatMoney, rubles, signed } from './money';
import { dayText, periodTitle, stretchText, type PeriodRef } from './period';

// Та же таблица, по которой проверяются тексты PDF на сервере (backend/tests/Unit/PdfTextTest.php):
// экран и PDF записывают суммы, даты, купюры и шаги списка действий одинаково.
const spec = JSON.parse(readFileSync(new URL('../../spec/print-text.json', import.meta.url), 'utf8')) as {
  money: Array<{ kopecks: number; text: string; rubles: string; signed: string }>;
  dates: Array<{ iso: string; text: string; day: string; dayWithYear: string }>;
  stretches: Array<{ from: string; to: string; text: string }>;
  periods: Array<{ kind: PeriodKind; year: number | null; index: number | null; title: string }>;
  notes: Array<{ notes: NoteCounts | null; text: string }>;
  names: Record<string, string>;
  actions: Array<{ action: PlanAction; text: string }>;
  noteIssues: Array<{ issue: { code: string; envelopeId: string | null; receiptIndex: number | null }; text: string }>;
  labels: Record<'document' | 'envelopeType' | 'place' | 'withdrawal' | 'receipt', Record<string, string>>;
};
const name = (id: string): string => spec.names[id] ?? 'конверт';

describe('тексты экрана совпадают с текстами PDF', () => {
  it('таблица примеров не пуста', () => {
    expect(spec.money.length).toBeGreaterThan(10);
    expect(spec.actions.length).toBeGreaterThan(10);
    expect(spec.noteIssues.length).toBeGreaterThan(5);
  });

  spec.money.forEach((example) => {
    it(`сумма ${example.kopecks}`, () => {
      expect(formatMoney(example.kopecks)).toBe(example.text);
      expect(rubles(example.kopecks)).toBe(example.rubles);
      expect(signed(example.kopecks)).toBe(example.signed);
    });
  });

  spec.dates.forEach((example) => {
    it(`дата ${example.iso}`, () => {
      expect(dateText(example.iso)).toBe(example.text);
      expect(dayText(example.iso)).toBe(example.day);
      expect(dayText(example.iso, true)).toBe(example.dayWithYear);
    });
  });

  spec.stretches.forEach((example) => {
    it(`отрезок ${example.from} – ${example.to}`, () => {
      expect(stretchText(example.from, example.to)).toBe(example.text);
    });
  });

  spec.periods.forEach((example) => {
    it(`период ${example.title}`, () => {
      expect(periodTitle({ kind: example.kind, year: example.year, index: example.index } as PeriodRef)).toBe(example.title);
    });
  });

  spec.notes.forEach((example, index) => {
    it(`купюры #${index}`, () => {
      expect(notesText(example.notes)).toBe(example.text);
    });
  });

  spec.actions.forEach((example, index) => {
    it(`шаг #${index} ${example.action.kind}`, () => {
      expect(actionText(example.action, name)).toBe(example.text);
    });
  });

  spec.noteIssues.forEach((example, index) => {
    it(`замечание о купюрах #${index} ${example.issue.code}`, () => {
      expect(noteIssueText(example.issue, name)).toBe(example.text);
    });
  });

  it('словари названий одинаковы', () => {
    expect(DOCUMENT_LABELS).toEqual(spec.labels.document);
    expect(TYPE_LABELS).toEqual(spec.labels.envelopeType);
    expect(PLACE_LABELS).toEqual(spec.labels.place);
    expect(WITHDRAWAL_LABELS).toEqual(spec.labels.withdrawal);
    expect(RECEIPT_LABELS).toEqual(spec.labels.receipt);
  });
});

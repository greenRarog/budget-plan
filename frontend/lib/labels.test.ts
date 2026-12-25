import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { NoteCounts, PeriodKind, PlanAction } from './api';
import {
  actionText,
  dateText,
  DOCUMENT_LABELS,
  LISTED_STEPS,
  listedSteps,
  NO_ATM,
  noStepsText,
  noteIssueText,
  NOTHING_BY_HAND,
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
  steps: {
    listed: string[];
    hidden: string[];
    nothing: string;
    noAtm: string;
    lists: Array<{ kinds: string[]; shown: string[]; empty: string | null }>;
  };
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

  it('в список попадают только шаги, которых не видно из таблицы листа', () => {
    expect(LISTED_STEPS).toEqual(spec.steps.listed);
    expect(NOTHING_BY_HAND).toBe(spec.steps.nothing);
    expect(NO_ATM).toBe(spec.steps.noAtm);
    expect(spec.steps.hidden.filter((kind) => LISTED_STEPS.includes(kind))).toEqual([]);

    const step = (kind: string): PlanAction => ({
      kind,
      plan: 100000,
      actual: 100000,
      envelopeId: 'e1',
      notes: null,
      newNotes: null,
      purpose: null,
      withdrawalKind: null,
    });
    expect(spec.steps.lists.length).toBeGreaterThan(3);
    for (const example of spec.steps.lists) {
      const actions = example.kinds.map(step);
      expect(listedSteps(actions).map((action) => action.kind)).toEqual(example.shown);
      if (example.empty !== null) {
        expect(noStepsText(actions)).toBe(example.empty);
      }
    }
  });

  it('словари названий одинаковы', () => {
    expect(DOCUMENT_LABELS).toEqual(spec.labels.document);
    expect(TYPE_LABELS).toEqual(spec.labels.envelopeType);
    expect(PLACE_LABELS).toEqual(spec.labels.place);
    expect(WITHDRAWAL_LABELS).toEqual(spec.labels.withdrawal);
    expect(RECEIPT_LABELS).toEqual(spec.labels.receipt);
  });
});

'use client';

import { useRouter } from 'next/navigation';
import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import {
  api,
  ApiError,
  DENOMINATIONS,
  type BudgetSummary,
  type CommitResult,
  type Place,
  type Preview,
  type ReceiptKind,
  type WithdrawalKind,
} from '@/lib/api';
import { DOCUMENT_LABELS, dateText, fieldError, PLACE_LABELS, violationText, WITHDRAWAL_LABELS } from '@/lib/labels';
import { formatMoney, rubles } from '@/lib/money';
import {
  applyHabits,
  canAnnotate,
  columns,
  emptyReceipt,
  summary,
  toWire,
  type NoteText,
  type SheetReceipt,
  type SheetRow,
  type SheetState,
  type SheetWithdrawal,
} from '@/lib/sheet';
import { useForm } from '@/lib/useForm';
import { ActionList } from './ActionList';
import { Amount } from './Amount';
import { DocumentFacts } from './DocumentFacts';
import { Notice } from './Notice';

/** Незаконченный лист, который хранится на сервере в зашифрованном виде. */
export type DraftRecord = { target: 'new' | number; requestKey: string; sheet: SheetState };

type Props = {
  budget: BudgetSummary;
  start: SheetState;
  /** Метка запроса: повтор отправки после потери связи не создаёт второй лист. */
  requestKey: string;
  /** Номер последнего листа, если он изменяется. */
  replaces: number | null;
  restored: boolean;
  onRestart: () => void;
};

type InputColumn = 'cash' | 'bank' | 'plus' | 'transfer';
const COLUMN_TITLES: Record<InputColumn, string> = {
  cash: 'Остаток наличными',
  bank: 'Остаток в банке',
  plus: 'Плюс',
  transfer: 'Перенос в банк',
};

function NoteInputs({ label, value, onChange }: { label: string; value: NoteText; onChange: (value: NoteText) => void }) {
  return (
    <fieldset className="notes-row">
      <legend>{label}</legend>
      {DENOMINATIONS.map((denomination) => (
        <label key={denomination}>
          {denomination.toLocaleString('ru-RU')}&nbsp;×{' '}
          <input
            className="cell-input count"
            inputMode="numeric"
            autoComplete="off"
            value={value[String(denomination)] ?? ''}
            onChange={(event) => onChange({ ...value, [String(denomination)]: event.target.value.replace(/\D/g, '').slice(0, 3) })}
          />
        </label>
      ))}
    </fieldset>
  );
}

export function SheetEditor({ budget, start, requestKey, replaces, restored, onRestart }: Props) {
  const router = useRouter();
  const [sheet, setSheet] = useState(start);
  // Блок примечаний к строкам свёрнут, пока в нём пусто: в продолженном и изменяемом листе он раскрыт сам.
  const [notesOpen, setNotesOpen] = useState(() => start.rows.some((row) => (row.note ?? '').trim() !== ''));
  const [answer, setAnswer] = useState<{ body: string; data: Preview } | null>(null);
  const [failure, setFailure] = useState<{ body: string; message: string } | null>(null);
  const [draft, setDraft] = useState<'none' | 'saved' | 'failed'>('none');
  const form = useForm();
  const stopDrafts = useRef(false);
  const savingDraft = useRef<Promise<void> | null>(null);
  const table = useRef<HTMLTableElement>(null);
  // Куда поставить фокус после добавления или удаления строки: с клавиатуры он не должен теряться.
  const focusNext = useRef<string | null>(null);

  useEffect(() => {
    if (focusNext.current !== null) {
      window.document.getElementById(focusNext.current)?.focus();
      focusNext.current = null;
    }
  });

  // Ctrl+Enter из любого места страницы ведёт к кнопке фиксации. Сама фиксация — отдельным нажатием.
  useEffect(() => {
    const toCommit = (event: globalThis.KeyboardEvent) => {
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        window.document.getElementById('commit')?.focus();
      }
    };
    window.addEventListener('keydown', toCommit);
    return () => window.removeEventListener('keydown', toCommit);
  }, []);

  const has = columns(sheet.type);
  const wire = useMemo(() => toWire(sheet), [sheet]);
  const body = useMemo(() => JSON.stringify({ form: wire.form, replaces }), [wire, replaces]);

  // Расчёт делает сервер. Пока человек печатает, запрос откладывается, а устаревший ответ не показывается как свежий.
  useEffect(() => {
    let active = true;
    const timer = window.setTimeout(() => {
      api<Preview>('POST', '/api/budget/documents/preview', JSON.parse(body)).then(
        (data) => {
          if (active) {
            setAnswer({ body, data });
          }
        },
        (error: unknown) => {
          if (active) {
            setFailure({ body, message: error instanceof ApiError ? error.message : 'Не удалось рассчитать лист.' });
          }
        },
      );
    }, 250);
    return () => {
      active = false;
      window.clearTimeout(timer);
    };
  }, [body]);

  // Черновик сохраняется на сервере: в хранилища браузера суммы не попадают.
  useEffect(() => {
    if (sheet === start) {
      return;
    }
    const timer = window.setTimeout(() => {
      if (stopDrafts.current) {
        return;
      }
      const record: DraftRecord = { target: replaces ?? 'new', requestKey, sheet };
      savingDraft.current = api('PUT', '/api/budget/draft', { draft: record }).then(
        () => setDraft('saved'),
        () => setDraft('failed'),
      );
    }, 1000);
    return () => window.clearTimeout(timer);
  }, [sheet, start, replaces, requestKey]);

  const current = answer !== null && answer.body === body;
  const preview = answer?.data ?? null;
  const failed = failure !== null && failure.body === body ? failure.message : null;
  const ready = current && preview !== null && preview.valid;
  const totals = summary(sheet);
  const names = useMemo(() => new Map(budget.tree.map((node) => [node.id, node.name])), [budget.tree]);
  const name = (id: string): string => names.get(id) ?? 'конверт';
  const computed = useMemo(
    () => new Map((preview?.document?.rows ?? []).map((row) => [row.envelopeId, row])),
    [preview],
  );
  const fieldErrors = useMemo(() => {
    const found = new Map<string, string>();
    if (current && preview !== null) {
      for (const error of preview.formErrors) {
        const key = wire.locate(error.path);
        if (key !== null && !found.has(key)) {
          found.set(key, fieldError(error.code));
        }
      }
    }
    return found;
  }, [current, preview, wire]);

  const inputColumns: InputColumn[] = [...(has.balances ? (['cash', 'bank'] as const) : []), ...(has.movement ? (['plus', 'transfer'] as const) : [])];
  const sheetRows = new Map(sheet.rows.map((row) => [row.envelopeId, row]));
  const visible = budget.tree.filter((node) => !node.archived && (node.kind === 'group' || sheetRows.has(node.id)));
  const envelopeOrder = visible.filter((node) => node.kind === 'envelope').map((node) => node.id);
  const annotatable = visible.filter((node) => node.kind === 'envelope' && canAnnotate(sheet.type, sheetRows.get(node.id) as SheetRow));

  function update(change: (sheet: SheetState) => SheetState) {
    setSheet(change);
  }

  function setRow(id: string, values: Partial<SheetRow>) {
    update((state) => ({ ...state, rows: state.rows.map((row) => (row.envelopeId === id ? { ...row, ...values } : row)) }));
  }

  function setReceipt(index: number, values: Partial<SheetReceipt>) {
    update((state) => ({ ...state, receipts: state.receipts.map((item, at) => (at === index ? { ...item, ...values } : item)) }));
  }

  function setWithdrawal(index: number, values: Partial<SheetWithdrawal>) {
    update((state) => ({ ...state, withdrawals: state.withdrawals.map((item, at) => (at === index ? { ...item, ...values } : item)) }));
  }

  /** Enter и стрелки ведут по столбцу, как по бумажному листу сверху вниз; Tab — по строке. */
  function onCellKey(event: KeyboardEvent<HTMLInputElement>) {
    const address = event.currentTarget.dataset.cell;
    if (address === undefined || event.altKey || event.metaKey || event.ctrlKey || event.shiftKey) {
      return;
    }
    const step = event.key === 'Enter' || event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0;
    if (step === 0) {
      return;
    }
    event.preventDefault();
    const [row, column] = address.split(':').map(Number);
    const find = (r: number, c: number) => table.current?.querySelector<HTMLInputElement>(`[data-cell="${r}:${c}"]`) ?? null;
    const target = find(row + step, column) ?? (event.key === 'Enter' ? (find(0, column + 1) ?? window.document.getElementById('commit')) : null);
    target?.focus();
  }

  async function commit() {
    stopDrafts.current = true;
    const result = await form.submit(async () => {
      // Сначала дожидаемся сохранения черновика: иначе опоздавший черновик пережил бы зафиксированный лист.
      await savingDraft.current;
      const request = { form: wire.form, stateVersion: budget.stateVersion, requestKey };
      return replaces === null
        ? api<CommitResult>('POST', '/api/budget/documents', request)
        : api<CommitResult>('PUT', `/api/budget/documents/${replaces}`, request);
    });
    if (result) {
      router.push(`/documents/${result.number}?done=1`);
    } else {
      stopDrafts.current = false;
    }
  }

  const title = replaces === null ? DOCUMENT_LABELS[sheet.type] : `Изменение листа № ${replaces}`;
  const habitsKnown = has.movement && sheet.rows.some((row) => budget.habits[row.envelopeId] !== undefined);
  const releasing = (preview?.document?.rows ?? []).filter((row) => row.cash.endPlan < row.cash.startPlan);
  const cashReceipts = sheet.receipts.map((receipt, index) => ({ receipt, index })).filter(({ receipt }) => receipt.place === 'cash' && receipt.amount.trim() !== '');
  const doc = preview?.document ?? null;
  const stale = current ? undefined : 'stale';
  let endCash = 0;
  let endBank = 0;
  for (const node of budget.tree) {
    if (node.kind === 'envelope') {
      const row = computed.get(node.id);
      endCash += row ? row.cash.endPlan : node.totals.cashPlan;
      endBank += row ? row.bank.endPlan : node.totals.bankPlan;
    }
  }

  return (
    <div>
      <h1>{title}</h1>
      {restored ? (
        <Notice>
          Продолжен незаконченный лист.{' '}
          <button type="button" className="link" onClick={onRestart}>
            Начать заново
          </button>
        </Notice>
      ) : null}

      <div className="card">
        <div className="inline-fields">
          <div className="field">
            <label htmlFor="sheet-date">Дата</label>
            <input
              id="sheet-date"
              type="date"
              value={sheet.date}
              max={budget.today}
              aria-invalid={fieldErrors.has('date') ? true : undefined}
              onChange={(event) => update((state) => ({ ...state, date: event.target.value }))}
            />
            {fieldErrors.has('date') ? <p className="field-error">{fieldErrors.get('date')}</p> : null}
          </div>
          <div className="field grow">
            <label htmlFor="sheet-note">Заметка</label>
            <input
              id="sheet-note"
              value={sheet.note}
              maxLength={500}
              autoComplete="off"
              onChange={(event) => update((state) => ({ ...state, note: event.target.value }))}
            />
          </div>
        </div>

        {has.receipts ? (
          <>
            <h2>Поступления</h2>
            <datalist id="sources">
              {budget.sources.map((source) => (
                <option key={source} value={source} />
              ))}
            </datalist>
            {sheet.receipts.length === 0 ? <p className="muted">Поступлений нет.</p> : null}
            {sheet.receipts.map((receipt, index) => (
              <div className="line" key={index} role="group" aria-label={`Поступление ${index + 1}`}>
                <div className="field grow">
                  <label htmlFor={`receipt-source-${index}`}>Источник</label>
                  <input
                    id={`receipt-source-${index}`}
                    list="sources"
                    value={receipt.source}
                    maxLength={120}
                    autoComplete="off"
                    autoFocus={index === 0 && !restored && replaces === null}
                    aria-invalid={fieldErrors.has(`receipt:${index}:source`) ? true : undefined}
                    onChange={(event) => setReceipt(index, { source: event.target.value })}
                  />
                  {fieldErrors.has(`receipt:${index}:source`) ? (
                    <p className="field-error">{fieldErrors.get(`receipt:${index}:source`)}</p>
                  ) : null}
                </div>
                <div className="field">
                  <label htmlFor={`receipt-amount-${index}`}>Сумма, ₽</label>
                  <input
                    id={`receipt-amount-${index}`}
                    className="money"
                    inputMode="decimal"
                    autoComplete="off"
                    value={receipt.amount}
                    aria-invalid={fieldErrors.has(`receipt:${index}:amount`) ? true : undefined}
                    onChange={(event) => setReceipt(index, { amount: event.target.value })}
                  />
                  {fieldErrors.has(`receipt:${index}:amount`) ? (
                    <p className="field-error">{fieldErrors.get(`receipt:${index}:amount`)}</p>
                  ) : null}
                </div>
                <div className="field">
                  <label htmlFor={`receipt-place-${index}`}>Куда пришло</label>
                  <select
                    id={`receipt-place-${index}`}
                    value={receipt.place}
                    onChange={(event) => setReceipt(index, { place: event.target.value as Place })}
                  >
                    <option value="bank">на карту</option>
                    <option value="cash">наличными</option>
                  </select>
                </div>
                {sheet.type === 'revision' ? null : (
                  <div className="field">
                    <label htmlFor={`receipt-kind-${index}`}>Что это</label>
                    <select
                      id={`receipt-kind-${index}`}
                      value={receipt.kind}
                      onChange={(event) => setReceipt(index, { kind: event.target.value as ReceiptKind })}
                    >
                      <option value="income">доход</option>
                      <option value="storage_return">возврат из хранения</option>
                    </select>
                  </div>
                )}
                {receipt.place === 'bank' ? (
                  <label className="check" title="Снимите отметку, если деньги на карту ещё не пришли">
                    <input
                      type="checkbox"
                      checked={receipt.alreadyCredited}
                      onChange={(event) => setReceipt(index, { alreadyCredited: event.target.checked })}
                    />
                    уже на карте
                  </label>
                ) : null}
                <button
                  type="button"
                  className="secondary small"
                  aria-label={`Убрать поступление ${index + 1}`}
                  onClick={() => {
                    focusNext.current = 'add-receipt';
                    update((state) => ({ ...state, receipts: state.receipts.filter((_, at) => at !== index) }));
                  }}
                >
                  Убрать
                </button>
              </div>
            ))}
            <p>
              <button
                type="button"
                id="add-receipt"
                className="secondary small"
                onClick={() => {
                  focusNext.current = `receipt-source-${sheet.receipts.length}`;
                  update((state) => ({ ...state, receipts: [...state.receipts, emptyReceipt(state.type)] }));
                }}
              >
                {sheet.type === 'revision' ? 'Добавить возврат из хранения' : 'Добавить поступление'}
              </button>
            </p>
          </>
        ) : null}
      </div>

      <div className="card">
        <h2>Лист</h2>
        <p className="hint above">
          {has.balances ? 'Остаток не менялся — не трогайте поле. Изменился — наберите новый. Не проверяли — сотрите. ' : ''}
          Enter и стрелки ↓ ↑ ведут по столбцу, Tab — по строке. Ctrl+Enter — к кнопке фиксации.
        </p>
        {habitsKnown ? (
          <p>
            <button type="button" className="secondary small" onClick={() => update((state) => applyHabits(state, budget.habits))}>
              Подставить суммы прошлого листа
            </button>
          </p>
        ) : null}
        <div className="scroll">
          <table className="grid sheet" ref={table}>
            <caption className="sr-only">{title}: строки конвертов, ₽</caption>
            <thead>
              <tr>
                <th scope="col">Конверт</th>
                {inputColumns.map((column) => (
                  <th scope="col" className="num" key={column}>
                    {COLUMN_TITLES[column]}
                  </th>
                ))}
                {has.balances && has.movement ? <th scope="col" className="num">Сумма</th> : null}
                <th scope="col" className="num">Итого наличными</th>
                <th scope="col" className="num">Итого в банке</th>
              </tr>
            </thead>
            <tbody>
              {visible.map((node) => {
                if (node.kind === 'group') {
                  return (
                    <tr key={node.id} className="group">
                      <th scope="rowgroup" colSpan={inputColumns.length + (has.balances && has.movement ? 4 : 3)} style={{ paddingLeft: `${0.6 + node.depth * 1.25}rem` }}>
                        {node.name}
                      </th>
                    </tr>
                  );
                }
                const row = sheetRows.get(node.id) as SheetRow;
                const index = envelopeOrder.indexOf(node.id);
                const result = computed.get(node.id);
                return (
                  <tr key={node.id}>
                    <th scope="row" style={{ paddingLeft: `${0.6 + node.depth * 1.25}rem` }}>
                      {node.name}
                      {node.id === budget.mainEnvelopeId ? <small className="tag"> основной</small> : null}
                    </th>
                    {inputColumns.map((column, at) => {
                      const key = `row:${node.id}:${column}`;
                      const error = fieldErrors.get(key);
                      const balance = column === 'cash' || column === 'bank';
                      const initial = column === 'cash' ? row.cashInitial : column === 'bank' ? row.bankInitial : '';
                      const value = row[column];
                      return (
                        <td key={column} className="num">
                          <input
                            className="cell-input"
                            inputMode="decimal"
                            autoComplete="off"
                            spellCheck={false}
                            data-cell={`${index}:${at}`}
                            aria-label={`${node.name}: ${COLUMN_TITLES[column].toLowerCase()}`}
                            aria-invalid={error ? true : undefined}
                            placeholder={balance ? 'не сверял' : undefined}
                            autoFocus={index === 0 && at === 0 && (!has.receipts || sheet.receipts.length === 0) && !restored && replaces === null}
                            value={value}
                            onChange={(event) => setRow(node.id, { [column]: event.target.value })}
                            onFocus={(event) => event.currentTarget.select()}
                            onKeyDown={onCellKey}
                          />
                          {error ? <small className="cell-note error">{error}</small> : null}
                          {!error && balance && sheet.type !== 'initial' && value.trim() !== '' && value !== initial ? (
                            <small className="cell-note">было {initial}</small>
                          ) : null}
                        </td>
                      );
                    })}
                    {has.balances && has.movement ? (
                      <td className={`num ${stale ?? ''}`}>{result ? formatMoney(result.sum) : '…'}</td>
                    ) : null}
                    <td className={`num ${stale ?? ''}`}>
                      {result ? <Amount plan={result.cash.endPlan} exact={result.cash.endExact} /> : sheet.type === 'quick' ? <Amount plan={node.totals.cashPlan} exact={node.totals.cashExact} /> : '…'}
                    </td>
                    <td className={`num ${stale ?? ''}`}>
                      {result ? <Amount plan={result.bank.endPlan} exact={result.bank.endExact} /> : sheet.type === 'quick' ? <Amount plan={node.totals.bankPlan} exact={node.totals.bankExact} /> : '…'}
                    </td>
                  </tr>
                );
              })}
            </tbody>
            <tfoot>
              <tr>
                <th scope="row">Итого</th>
                {inputColumns.map((column) => (
                  <td key={column} className="num">
                    {column === 'plus' ? formatMoney(totals.distributed) : ''}
                  </td>
                ))}
                {has.balances && has.movement ? <td /> : null}
                <td className={`num ${stale ?? ''}`}>{doc || sheet.type === 'quick' ? formatMoney(endCash) : '…'}</td>
                <td className={`num ${stale ?? ''}`}>{doc || sheet.type === 'quick' ? formatMoney(endBank) : '…'}</td>
              </tr>
            </tfoot>
          </table>
        </div>
        {has.movement ? (
          <p className="sheet-status" role="status">
            Поступило {rubles(totals.incoming)} · разложено {rubles(totals.distributed)} ·{' '}
            <strong>
              {totals.remaining >= 0
                ? `осталось распределить ${rubles(totals.remaining)}`
                : `разложено лишнего ${rubles(-totals.remaining)}`}
            </strong>
          </p>
        ) : null}
      </div>

      <details className="card" open={notesOpen} onToggle={(event) => setNotesOpen(event.currentTarget.open)}>
        <summary>Примечания к строкам</summary>
        <p className="hint above">Короткая пометка к конверту, как на полях бумажного листа. Печатается под его названием в листе и в PDF.</p>
        {annotatable.length === 0 ? <p>Примечание можно добавить к строке, в которой есть сумма.</p> : null}
        {annotatable.map((node) => {
          const error = fieldErrors.get(`row:${node.id}:note`);
          return (
            <div className="field" key={node.id}>
              <label htmlFor={`row-note-${node.id}`}>{node.name}</label>
              <input
                id={`row-note-${node.id}`}
                aria-label={`${node.name}: примечание`}
                aria-invalid={error ? true : undefined}
                value={sheetRows.get(node.id)?.note ?? ''}
                maxLength={120}
                autoComplete="off"
                onChange={(event) => setRow(node.id, { note: event.target.value })}
              />
              {error ? <p className="field-error">{error}</p> : null}
            </div>
          );
        })}
      </details>

      {has.withdrawals ? (
        <div className="card">
          <h2>Изъятия из конвертов</h2>
          <p className="hint above">Деньги, которые уходят из бюджета: на хранение (например, в сейф) или на целевой расход.</p>
          <datalist id="purposes">
            {budget.purposes.map((purpose) => (
              <option key={purpose} value={purpose} />
            ))}
          </datalist>
          {sheet.withdrawals.map((item, index) => (
            <div className="line" key={index} role="group" aria-label={`Изъятие ${index + 1}`}>
              <div className="field">
                <label htmlFor={`withdrawal-envelope-${index}`}>Конверт</label>
                <select
                  id={`withdrawal-envelope-${index}`}
                  value={item.envelopeId}
                  onChange={(event) => setWithdrawal(index, { envelopeId: event.target.value })}
                >
                  {envelopeOrder.map((id) => (
                    <option key={id} value={id}>
                      {name(id)}
                    </option>
                  ))}
                </select>
              </div>
              <div className="field">
                <label htmlFor={`withdrawal-place-${index}`}>Откуда</label>
                <select
                  id={`withdrawal-place-${index}`}
                  value={item.place}
                  onChange={(event) => setWithdrawal(index, { place: event.target.value as Place })}
                >
                  <option value="cash">{PLACE_LABELS.cash}</option>
                  <option value="bank">{PLACE_LABELS.bank}</option>
                </select>
              </div>
              <div className="field">
                <label htmlFor={`withdrawal-kind-${index}`}>Куда</label>
                <select
                  id={`withdrawal-kind-${index}`}
                  value={item.kind}
                  onChange={(event) => setWithdrawal(index, { kind: event.target.value as WithdrawalKind })}
                >
                  <option value="storage">{WITHDRAWAL_LABELS.storage}</option>
                  <option value="target_expense">{WITHDRAWAL_LABELS.target_expense}</option>
                </select>
              </div>
              <div className="field">
                <label htmlFor={`withdrawal-amount-${index}`}>Сумма, ₽</label>
                <input
                  id={`withdrawal-amount-${index}`}
                  className="money"
                  inputMode="decimal"
                  autoComplete="off"
                  value={item.amount}
                  aria-invalid={fieldErrors.has(`withdrawal:${index}:amount`) ? true : undefined}
                  onChange={(event) => setWithdrawal(index, { amount: event.target.value })}
                />
                {fieldErrors.has(`withdrawal:${index}:amount`) ? (
                  <p className="field-error">{fieldErrors.get(`withdrawal:${index}:amount`)}</p>
                ) : null}
              </div>
              <div className="field grow">
                <label htmlFor={`withdrawal-purpose-${index}`}>Назначение</label>
                <input
                  id={`withdrawal-purpose-${index}`}
                  list="purposes"
                  value={item.purpose}
                  maxLength={120}
                  autoComplete="off"
                  onChange={(event) => setWithdrawal(index, { purpose: event.target.value })}
                />
              </div>
              <button
                type="button"
                className="secondary small"
                aria-label={`Убрать изъятие ${index + 1}`}
                onClick={() => {
                  focusNext.current = 'add-withdrawal';
                  update((state) => ({ ...state, withdrawals: state.withdrawals.filter((_, at) => at !== index) }));
                }}
              >
                Убрать
              </button>
            </div>
          ))}
          <p>
            <button
              type="button"
              id="add-withdrawal"
              className="secondary small"
              disabled={envelopeOrder.length === 0}
              onClick={() => {
                focusNext.current = `withdrawal-envelope-${sheet.withdrawals.length}`;
                update((state) => ({
                  ...state,
                  withdrawals: [...state.withdrawals, { envelopeId: envelopeOrder[0], place: 'cash', kind: 'storage', amount: '', purpose: '' }],
                }));
              }}
            >
              Добавить изъятие
            </button>
          </p>
        </div>
      ) : null}

      {has.movement ? (
        <details className="card">
          <summary>Купюры</summary>
          <fieldset>
            <legend className="legend">Банкомат выдаёт</legend>
            <div className="checks">
              {DENOMINATIONS.map((value) => (
                <label key={value}>
                  <input
                    type="checkbox"
                    checked={sheet.atmDenominations.includes(value)}
                    onChange={(event) =>
                      update((state) => ({
                        ...state,
                        atmDenominations: event.target.checked
                          ? [...state.atmDenominations, value]
                          : state.atmDenominations.filter((item) => item !== value),
                      }))
                    }
                  />
                  {value.toLocaleString('ru-RU')} ₽
                </label>
              ))}
            </div>
            {fieldErrors.has('atm') ? <p className="field-error">Отметьте хотя бы один номинал.</p> : null}
          </fieldset>
          {cashReceipts.map(({ receipt, index }) => (
            <NoteInputs
              key={index}
              label={`Купюры поступления «${receipt.source.trim() || index + 1}»`}
              value={receipt.notes}
              onChange={(notes) => setReceipt(index, { notes })}
            />
          ))}
          {releasing.map((row) => (
            <NoteInputs
              key={row.envelopeId}
              label={`Какие купюры достаёте из конверта «${name(row.envelopeId)}»`}
              value={sheet.released[row.envelopeId] ?? {}}
              onChange={(notes) => update((state) => ({ ...state, released: { ...state.released, [row.envelopeId]: notes } }))}
            />
          ))}
          <p className="hint">Если купюры не названы, принимается набор от крупных к мелким.</p>
        </details>
      ) : null}

      <section className="card" aria-labelledby="review-title">
        <h2 id="review-title">Проверка</h2>
        {failed !== null ? <Notice kind="error">{failed}</Notice> : null}
        {failed === null && !current ? <p className="muted">Пересчитываю…</p> : null}
        {current && preview !== null ? (
          <>
            {preview.formErrors.length > 0 ? <p className="problem">Исправьте отмеченные поля.</p> : null}
            {preview.violations.length > 0 ? (
              <ul className="problems" aria-label="Что мешает зафиксировать">
                {preview.violations.map((violation, index) => (
                  <li key={index}>{violationText(violation, name)}</li>
                ))}
              </ul>
            ) : null}
            {doc !== null ? <DocumentFacts document={doc} /> : null}
            {preview.plan !== null ? (
              <>
                <h3>Что сделать руками</h3>
                <ActionList plan={preview.plan} name={name} />
              </>
            ) : null}
          </>
        ) : null}
        {form.error ? (
          <Notice kind="error">
            {form.error}{' '}
            <button type="button" className="link" onClick={() => window.location.reload()}>
              Обновить страницу
            </button>
          </Notice>
        ) : null}
        {replaces === null && budget.documents.count > 0 ? (
          <p className="hint above">
            После фиксации лист № {budget.documents.count} от {dateText(budget.documents.lastDate ?? budget.today)} изменить будет нельзя.
          </p>
        ) : null}
        <div className="actions">
          <button
            type="button"
            id="commit"
            aria-disabled={!ready || form.busy}
            onClick={() => {
              if (ready && !form.busy) {
                void commit();
              }
            }}
          >
            {replaces === null ? 'Зафиксировать' : 'Сохранить изменения'}
          </button>
          <span className="muted" role="status">
            {form.busy ? 'Сохраняю…' : ready ? '' : current ? 'Сначала исправьте то, что мешает.' : ''}
          </span>
          {draft === 'saved' ? <span className="muted">Черновик сохранён.</span> : null}
          {draft === 'failed' ? <span className="muted">Черновик не сохранён: нет связи.</span> : null}
        </div>
      </section>
    </div>
  );
}

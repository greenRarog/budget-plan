'use client';

import Link from 'next/link';
import { useEffect, useRef, useState } from 'react';
import { Account } from '@/components/Account';
import { Notice } from '@/components/Notice';
import { WithBudget } from '@/components/WithBudget';
import { api, ApiError, type BudgetSummary, type EnvelopeType, type NodeKind, type TreeNode } from '@/lib/api';
import { treeError, TYPE_LABELS } from '@/lib/labels';
import { move, ordered, parentOptions, path, remove, setParent, toWireTree } from '@/lib/tree';
import { useForm } from '@/lib/useForm';

type EditNode = TreeNode & { used: boolean; hasMoney: boolean };

function fromBudget(budget: BudgetSummary): EditNode[] {
  return budget.tree.map((node) => ({
    id: node.id,
    kind: node.kind,
    name: node.name,
    parentId: node.parentId,
    type: node.type,
    archived: node.archived,
    used: node.used,
    hasMoney:
      node.kind === 'envelope' &&
      (node.totals.cashPlan !== 0 || node.totals.cashExact !== 0 || node.totals.bankPlan !== 0 || node.totals.bankExact !== 0),
  }));
}

function Editor({ budget }: { budget: BudgetSummary }) {
  const [base, setBase] = useState(budget);
  const [nodes, setNodes] = useState<EditNode[]>(() => fromBudget(budget));
  const [mainId, setMainId] = useState<string | null>(budget.mainEnvelopeId);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [general, setGeneral] = useState<string[]>([]);
  const [saved, setSaved] = useState(false);
  const form = useForm();
  // Куда вернуть фокус после перестановки строк или появления новой строки.
  const focusNext = useRef<string | null>(null);

  useEffect(() => {
    if (focusNext.current !== null) {
      document.getElementById(focusNext.current)?.focus();
      focusNext.current = null;
    }
  });

  const rows = ordered(nodes);
  const locked = base.documents.count > 0;
  const dirty =
    mainId !== base.mainEnvelopeId || JSON.stringify(toWireTree(nodes)) !== JSON.stringify(toWireTree(fromBudget(base)));

  function change(next: EditNode[]) {
    setSaved(false);
    setNodes(next);
  }

  function patch(id: string, values: Partial<EditNode>) {
    change(nodes.map((node) => (node.id === id ? { ...node, ...values } : node)));
  }

  function add(kind: NodeKind) {
    const id = crypto.randomUUID();
    focusNext.current = `name-${id}`;
    change([
      ...nodes,
      { id, kind, name: '', parentId: null, type: kind === 'envelope' ? 'current' : null, archived: false, used: false, hasMoney: false },
    ]);
  }

  function shift(id: string, direction: -1 | 1) {
    focusNext.current = `${direction === -1 ? 'up' : 'down'}-${id}`;
    change(move(nodes, id, direction));
  }

  function drop(id: string) {
    if (mainId === id) {
      setMainId(null);
    }
    focusNext.current = 'add-envelope';
    change(remove(nodes, id));
  }

  async function save() {
    setSaved(false);
    setErrors({});
    setGeneral([]);
    const outcome: { rejected: ApiError | null } = { rejected: null };
    const result = await form.submit(async () => {
      try {
        return await api<BudgetSummary>('PUT', '/api/budget/tree', {
          stateVersion: base.stateVersion,
          mainEnvelopeId: mainId,
          nodes: toWireTree(nodes),
        });
      } catch (error) {
        if (error instanceof ApiError && error.code === 'tree_rejected') {
          outcome.rejected = error;
          return undefined;
        }
        throw error;
      }
    });
    if (outcome.rejected !== null) {
      const byNode: Record<string, string[]> = {};
      const rest: string[] = [];
      for (const item of (outcome.rejected.details.errors ?? []) as Array<{ code: string; nodeId: string | null }>) {
        const known = item.nodeId !== null && nodes.some((node) => node.id === item.nodeId);
        if (known && item.nodeId !== null) {
          byNode[item.nodeId] = [...(byNode[item.nodeId] ?? []), treeError(item.code)];
        } else {
          rest.push(treeError(item.code));
        }
      }
      setErrors(byNode);
      setGeneral(rest.length > 0 || Object.keys(byNode).length > 0 ? rest : [outcome.rejected.message]);
      const first = rows.find(({ node }) => byNode[node.id] !== undefined);
      if (first !== undefined) {
        focusNext.current = `name-${first.node.id}`;
      }
      return;
    }
    if (result) {
      setBase(result);
      setNodes(fromBudget(result));
      setMainId(result.mainEnvelopeId);
      setSaved(true);
    }
  }

  const invalid = Object.keys(errors).length;

  return (
    <>
      <h1>Конверты</h1>
      <p>Это строки вашего листа. Группы нужны только для порядка: деньги лежат в конвертах.</p>
      {saved ? <Notice kind="ok">Сохранено.</Notice> : null}
      {form.error ? <Notice kind="error">{form.error}</Notice> : null}
      {invalid > 0 || general.length > 0 ? (
        <Notice kind="error">
          Конверты не сохранены.{invalid > 0 ? ' Исправьте отмеченные строки.' : ''} {general.join(' ')}
        </Notice>
      ) : null}
      <div className="card">
        {rows.length === 0 ? (
          <p className="muted">Конвертов пока нет. Добавьте первый.</p>
        ) : (
          <div className="scroll">
            <table className="grid tree-editor">
              <caption className="sr-only">Конверты и группы</caption>
              <thead>
                <tr>
                  <th scope="col">Название</th>
                  <th scope="col">Тип</th>
                  <th scope="col">В группе</th>
                  <th scope="col">Архив</th>
                  <th scope="col">Порядок</th>
                  <th scope="col">
                    <span className="sr-only">Удаление</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {rows.map(({ node, depth }) => {
                  const title = node.name.trim() === '' ? 'без названия' : node.name.trim();
                  const rowErrors = errors[node.id];
                  const isMain = mainId === node.id;
                  return (
                    <tr key={node.id} className={node.kind === 'group' ? 'group' : undefined}>
                      <td style={{ paddingLeft: `${0.4 + depth * 1.25}rem` }}>
                        <input
                          id={`name-${node.id}`}
                          className="cell-input text"
                          value={node.name}
                          maxLength={80}
                          placeholder={node.kind === 'group' ? 'Название группы' : 'Название конверта'}
                          aria-label={node.kind === 'group' ? 'Название группы' : 'Название конверта'}
                          aria-invalid={rowErrors ? true : undefined}
                          aria-describedby={rowErrors ? `error-${node.id}` : undefined}
                          onChange={(event) => patch(node.id, { name: event.target.value })}
                          autoComplete="off"
                        />
                        {isMain ? <small className="tag"> основной</small> : null}
                        {rowErrors ? (
                          <p className="field-error" id={`error-${node.id}`}>
                            {rowErrors.join(' ')}
                          </p>
                        ) : null}
                      </td>
                      <td>
                        {node.kind === 'group' ? (
                          <span className="muted">группа</span>
                        ) : (
                          <select
                            aria-label={`Тип: ${title}`}
                            value={node.type ?? 'current'}
                            disabled={node.used}
                            onChange={(event) => patch(node.id, { type: event.target.value as EnvelopeType })}
                          >
                            {(Object.keys(TYPE_LABELS) as EnvelopeType[]).map((type) => (
                              <option key={type} value={type}>
                                {TYPE_LABELS[type]}
                              </option>
                            ))}
                          </select>
                        )}
                      </td>
                      <td>
                        <select
                          aria-label={`В группе: ${title}`}
                          value={node.parentId ?? ''}
                          onChange={(event) => {
                            focusNext.current = `name-${node.id}`;
                            change(setParent(nodes, node.id, event.target.value === '' ? null : event.target.value));
                          }}
                        >
                          <option value="">— верхний уровень —</option>
                          {parentOptions(nodes, node.id).map((option) => (
                            <option key={option.id} value={option.id}>
                              {option.label}
                            </option>
                          ))}
                        </select>
                      </td>
                      <td className="center">
                        {node.kind === 'envelope' ? (
                          <input
                            type="checkbox"
                            aria-label={`В архиве: ${title}`}
                            checked={node.archived}
                            disabled={!node.archived && (node.hasMoney || isMain)}
                            title={node.hasMoney ? 'В конверте есть деньги' : undefined}
                            onChange={(event) => patch(node.id, { archived: event.target.checked })}
                          />
                        ) : null}
                      </td>
                      <td className="nowrap">
                        <button
                          type="button"
                          id={`up-${node.id}`}
                          className="secondary small"
                          aria-label={`Выше: ${title}`}
                          disabled={move(nodes, node.id, -1) === nodes}
                          onClick={() => shift(node.id, -1)}
                        >
                          ↑
                        </button>{' '}
                        <button
                          type="button"
                          id={`down-${node.id}`}
                          className="secondary small"
                          aria-label={`Ниже: ${title}`}
                          disabled={move(nodes, node.id, 1) === nodes}
                          onClick={() => shift(node.id, 1)}
                        >
                          ↓
                        </button>
                      </td>
                      <td>
                        {node.used ? null : (
                          <button
                            type="button"
                            className="secondary small"
                            aria-label={`Удалить: ${title}`}
                            onClick={() => drop(node.id)}
                          >
                            Удалить
                          </button>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
        <div className="actions spaced">
          <button type="button" id="add-envelope" className="secondary" onClick={() => add('envelope')}>
            Добавить конверт
          </button>
          <button type="button" className="secondary" onClick={() => add('group')}>
            Добавить группу
          </button>
        </div>
        <div className="field main-envelope">
          <label htmlFor="main-envelope">Основной конверт</label>
          {/* Один список вместо отметки в каждой строке: до него всегда можно дойти клавишей Tab. */}
          <select
            id="main-envelope"
            value={mainId ?? ''}
            disabled={locked}
            aria-describedby="main-envelope-hint"
            onChange={(event) => {
              setSaved(false);
              setMainId(event.target.value === '' ? null : event.target.value);
            }}
          >
            <option value="">— не выбран —</option>
            {rows
              .filter(({ node }) => node.kind === 'envelope' && !node.archived)
              .map(({ node }) => (
                <option key={node.id} value={node.id}>
                  {path(nodes, node.id)}
                </option>
              ))}
          </select>
          <p className="hint" id="main-envelope-hint">
            Его банковская часть — это ваша карта. {locked ? 'После первого листа сменить его нельзя.' : 'После первого листа сменить его будет нельзя.'}
          </p>
        </div>
        <div className="actions">
          <button type="button" onClick={() => void save()} disabled={form.busy}>
            Сохранить
          </button>
          {dirty ? <span className="muted">Есть несохранённые изменения.</span> : null}
        </div>
        <p className="hint">
          Конверт, который уже был в листах, нельзя удалить и нельзя сменить его тип: его можно убрать в архив, когда
          он пуст.
        </p>
      </div>
      {!dirty && base.documents.count === 0 && base.mainEnvelopeId !== null ? (
        <p className="links">
          <Link href="/documents/new?type=initial">Внести начальные остатки</Link>
        </p>
      ) : null}
    </>
  );
}

export default function EnvelopesPage() {
  return (
    <Account wide>
      <WithBudget>{(budget) => <Editor budget={budget} />}</WithBudget>
    </Account>
  );
}

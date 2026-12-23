// Дерево конвертов при редактировании. Порядок строк в списке задаёт порядок внутри группы.

import type { TreeNode } from './api';

export type Placed<T extends TreeNode> = { node: T; depth: number };

/** Строки в порядке дерева: группа, затем её содержимое. Потерянные строки показываются на верхнем уровне. */
export function ordered<T extends TreeNode>(nodes: T[]): Array<Placed<T>> {
  const ids = new Set(nodes.map((node) => node.id));
  const children = new Map<string | null, T[]>();
  for (const node of nodes) {
    const parent = node.parentId !== null && ids.has(node.parentId) ? node.parentId : null;
    children.set(parent, [...(children.get(parent) ?? []), node]);
  }
  const result: Array<Placed<T>> = [];
  const seen = new Set<string>();
  const walk = (parent: string | null, depth: number): void => {
    for (const node of children.get(parent) ?? []) {
      if (seen.has(node.id)) {
        continue;
      }
      seen.add(node.id);
      result.push({ node, depth });
      walk(node.id, depth + 1);
    }
  };
  walk(null, 0);
  return result;
}

function descendants(nodes: TreeNode[], id: string): Set<string> {
  const found = new Set<string>([id]);
  let grew = true;
  while (grew) {
    grew = false;
    for (const node of nodes) {
      if (node.parentId !== null && found.has(node.parentId) && !found.has(node.id)) {
        found.add(node.id);
        grew = true;
      }
    }
  }
  return found;
}

/** Путь к строке: «Дом / Ремонт». */
export function path(nodes: TreeNode[], id: string): string {
  const byId = new Map(nodes.map((node) => [node.id, node]));
  const names: string[] = [];
  let current = byId.get(id);
  for (let guard = 0; current !== undefined && guard < 100; guard++) {
    names.unshift(current.name.trim() === '' ? 'без названия' : current.name.trim());
    current = current.parentId === null ? undefined : byId.get(current.parentId);
  }
  return names.join(' / ');
}

/** Группы, в которые можно вложить строку: все, кроме неё самой и её содержимого. */
export function parentOptions(nodes: TreeNode[], id: string): Array<{ id: string; label: string }> {
  const own = descendants(nodes, id);
  return ordered(nodes)
    .filter(({ node }) => node.kind === 'group' && !own.has(node.id))
    .map(({ node }) => ({ id: node.id, label: path(nodes, node.id) }));
}

/** Сдвигает строку выше или ниже среди соседей по группе. */
export function move<T extends TreeNode>(nodes: T[], id: string, direction: -1 | 1): T[] {
  const node = nodes.find((item) => item.id === id);
  if (node === undefined) {
    return nodes;
  }
  const siblings = nodes.filter((item) => item.parentId === node.parentId);
  const neighbour = siblings[siblings.indexOf(node) + direction];
  if (neighbour === undefined) {
    return nodes;
  }
  const result = [...nodes];
  const from = result.indexOf(node);
  const to = result.indexOf(neighbour);
  result[from] = neighbour;
  result[to] = node;
  return result;
}

/** Переносит строку в другую группу, в её конец. */
export function setParent<T extends TreeNode>(nodes: T[], id: string, parentId: string | null): T[] {
  const node = nodes.find((item) => item.id === id);
  if (node === undefined || node.parentId === parentId || (parentId !== null && descendants(nodes, id).has(parentId))) {
    return nodes;
  }
  return [...nodes.filter((item) => item.id !== id), { ...node, parentId }];
}

/** Убирает строку. Содержимое группы переходит на уровень выше. */
export function remove<T extends TreeNode>(nodes: T[], id: string): T[] {
  const node = nodes.find((item) => item.id === id);
  if (node === undefined) {
    return nodes;
  }
  return nodes
    .filter((item) => item.id !== id)
    .map((item) => (item.parentId === id ? { ...item, parentId: node.parentId } : item));
}

/** Список для сервера: в порядке дерева, только нужные поля. */
export function toWireTree(nodes: TreeNode[]): TreeNode[] {
  return ordered(nodes).map(({ node }) => ({
    id: node.id,
    kind: node.kind,
    name: node.name,
    parentId: node.parentId,
    type: node.kind === 'envelope' ? node.type : null,
    archived: node.kind === 'envelope' ? node.archived : false,
  }));
}

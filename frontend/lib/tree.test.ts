import { describe, expect, it } from 'vitest';
import type { TreeNode } from './api';
import { move, ordered, parentOptions, path, remove, setParent, toWireTree } from './tree';

function item(id: string, parentId: string | null = null, kind: 'group' | 'envelope' = 'envelope'): TreeNode {
  return { id, kind, name: id.toUpperCase(), parentId, type: kind === 'envelope' ? 'current' : null, archived: false };
}

// Порядок в списке намеренно перемешан: дерево обязано собраться по родителям.
const nodes: TreeNode[] = [
  item('food'),
  item('tools', 'repair'),
  item('home', null, 'group'),
  item('repair', 'home', 'group'),
  item('paint', 'repair'),
  item('rent', 'home'),
];
const ids = (list: TreeNode[]) => ordered(list).map(({ node, depth }) => `${node.id}:${depth}`);

describe('дерево конвертов при редактировании', () => {
  it('показывает группу и следом её содержимое, три уровня', () => {
    expect(ids(nodes)).toEqual(['food:0', 'home:0', 'repair:1', 'tools:2', 'paint:2', 'rent:1']);
    expect(path(nodes, 'paint')).toBe('HOME / REPAIR / PAINT');
  });

  it('строка с потерянной группой остаётся видна на верхнем уровне', () => {
    expect(ids([item('a', 'nowhere'), item('b')])).toEqual(['a:0', 'b:0']);
  });

  it('сдвигает строку только среди соседей по группе', () => {
    expect(ids(move(nodes, 'paint', -1))).toEqual(['food:0', 'home:0', 'repair:1', 'paint:2', 'tools:2', 'rent:1']);
    expect(ids(move(nodes, 'repair', 1))).toEqual(['food:0', 'home:0', 'rent:1', 'repair:1', 'tools:2', 'paint:2']);
    expect(ids(move(nodes, 'home', -1))).toEqual(['home:0', 'repair:1', 'tools:2', 'paint:2', 'rent:1', 'food:0']);
    // Крайнюю строку сдвинуть дальше некуда.
    expect(move(nodes, 'food', -1)).toBe(nodes);
    expect(move(nodes, 'rent', 1)).toBe(nodes);
    expect(move(nodes, 'missing', 1)).toBe(nodes);
  });

  it('предлагает для вложения все группы, кроме самой строки и её содержимого', () => {
    expect(parentOptions(nodes, 'food')).toEqual([
      { id: 'home', label: 'HOME' },
      { id: 'repair', label: 'HOME / REPAIR' },
    ]);
    expect(parentOptions(nodes, 'home')).toEqual([]);
    expect(parentOptions(nodes, 'repair')).toEqual([{ id: 'home', label: 'HOME' }]);
  });

  it('переносит строку в конец другой группы и не допускает цикла', () => {
    expect(ids(setParent(nodes, 'food', 'repair'))).toEqual(['home:0', 'repair:1', 'tools:2', 'paint:2', 'food:2', 'rent:1']);
    expect(ids(setParent(nodes, 'paint', null))).toEqual(['food:0', 'home:0', 'repair:1', 'tools:2', 'rent:1', 'paint:0']);
    expect(setParent(nodes, 'home', 'repair')).toBe(nodes);
    expect(setParent(nodes, 'home', 'home')).toBe(nodes);
    expect(setParent(nodes, 'rent', 'home')).toBe(nodes);
  });

  it('при удалении группы её содержимое поднимается на уровень выше', () => {
    expect(ids(remove(nodes, 'repair'))).toEqual(['food:0', 'home:0', 'tools:1', 'paint:1', 'rent:1']);
    expect(ids(remove(nodes, 'home'))).toEqual(['food:0', 'repair:0', 'tools:1', 'paint:1', 'rent:0']);
    expect(remove(nodes, 'missing')).toBe(nodes);
  });

  it('отправляет серверу строки в порядке дерева и без лишних полей', () => {
    const extra = [...nodes.map((node) => ({ ...node, used: true })), { ...item('g2', null, 'group'), type: 'current' as const, archived: true }];

    const wire = toWireTree(extra);

    expect(wire.map((node) => node.id)).toEqual(['food', 'home', 'repair', 'tools', 'paint', 'rent', 'g2']);
    expect(Object.keys(wire[0])).toEqual(['id', 'kind', 'name', 'parentId', 'type', 'archived']);
    expect(wire[6]).toMatchObject({ kind: 'group', type: null, archived: false });
  });
});

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tree;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeState;

/**
 * Дерево групп и конвертов владельца (R03). Глубина не ограничена, порядок задаёт владелец.
 * Узлы хранятся в порядке показа: группа, затем всё её содержимое.
 */
final readonly class EnvelopeTree
{
    public const int MAX_NODES = 500;
    public const int MAX_NAME_LENGTH = 80;

    /** @var list<TreeNode> в порядке показа */
    public array $nodes;

    /** @var array<string, TreeNode> */
    private array $byId;

    /** @var array<string, list<string>> дети по родителю, корень под ключом '' */
    private array $children;

    /** @var array<string, int> */
    private array $depths;

    /**
     * @param array<string, TreeNode> $byId
     * @param array<string, list<string>> $children
     */
    private function __construct(array $byId, array $children)
    {
        $this->byId = $byId;
        $this->children = $children;
        $ordered = [];
        $depths = [];
        $walk = function (string $parentKey, int $depth) use (&$walk, &$ordered, &$depths, $byId, $children): void {
            foreach ($children[$parentKey] ?? [] as $id) {
                $ordered[] = $byId[$id];
                $depths[$id] = $depth;
                $walk($id, $depth + 1);
            }
        };
        $walk('', 0);
        $this->nodes = $ordered;
        $this->depths = $depths;
    }

    public static function empty(): self
    {
        return new self([], []);
    }

    /**
     * Проверяет строение и собирает дерево. При ошибках дерево не создаётся.
     *
     * @param list<TreeNode> $nodes порядок соседей — порядок в списке
     * @return array{0: ?self, 1: list<TreeError>}
     */
    public static function build(array $nodes): array
    {
        $errors = [];
        if (count($nodes) > self::MAX_NODES) {
            return [null, [new TreeError(TreeErrorCode::TooManyNodes)]];
        }

        $byId = [];
        foreach ($nodes as $node) {
            if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $node->id) !== 1) {
                $errors[] = new TreeError(TreeErrorCode::BadId, $node->id);
                continue;
            }
            if (isset($byId[$node->id])) {
                $errors[] = new TreeError(TreeErrorCode::DuplicateId, $node->id);
                continue;
            }
            $byId[$node->id] = $node;
        }
        if ($errors !== []) {
            return [null, $errors];
        }

        $children = [];
        foreach ($nodes as $node) {
            $name = trim($node->name);
            if ($name === '') {
                $errors[] = new TreeError(TreeErrorCode::EmptyName, $node->id);
            } elseif (mb_strlen($name) > self::MAX_NAME_LENGTH) {
                $errors[] = new TreeError(TreeErrorCode::NameTooLong, $node->id);
            }
            if ($node->isEnvelope() && $node->type === null) {
                $errors[] = new TreeError(TreeErrorCode::TypeRequired, $node->id);
            }
            if (!$node->isEnvelope() && $node->type !== null) {
                $errors[] = new TreeError(TreeErrorCode::TypeNotAllowed, $node->id);
            }
            if (!$node->isEnvelope() && $node->archived) {
                $errors[] = new TreeError(TreeErrorCode::GroupArchived, $node->id);
            }
            if ($node->parentId !== null) {
                $parent = $byId[$node->parentId] ?? null;
                if ($parent === null) {
                    $errors[] = new TreeError(TreeErrorCode::UnknownParent, $node->id);
                    continue;
                }
                if ($parent->isEnvelope()) {
                    $errors[] = new TreeError(TreeErrorCode::ParentNotGroup, $node->id);
                    continue;
                }
            }
            $children[$node->parentId ?? ''][] = $node->id;
        }

        // Цикл: от узла вверх по родителям нельзя вернуться к нему самому.
        foreach ($byId as $node) {
            $seen = [$node->id => true];
            $cursor = $node->parentId;
            while ($cursor !== null && isset($byId[$cursor])) {
                if (isset($seen[$cursor])) {
                    $errors[] = new TreeError(TreeErrorCode::Cycle, $node->id);
                    break;
                }
                $seen[$cursor] = true;
                $cursor = $byId[$cursor]->parentId;
            }
        }

        // Соседи с одинаковым названием неразличимы на листе.
        foreach ($children as $ids) {
            $names = [];
            foreach ($ids as $id) {
                $key = mb_strtolower(trim($byId[$id]->name));
                if ($key !== '' && isset($names[$key])) {
                    $errors[] = new TreeError(TreeErrorCode::DuplicateName, $id);
                }
                $names[$key] = true;
            }
        }

        if ($errors !== []) {
            return [null, $errors];
        }

        $clean = [];
        foreach ($byId as $id => $node) {
            $clean[$id] = new TreeNode($id, $node->kind, trim($node->name), $node->parentId, $node->type, $node->archived);
        }

        return [new self($clean, $children), []];
    }

    public function node(string $id): ?TreeNode
    {
        return $this->byId[$id] ?? null;
    }

    public function depth(string $id): int
    {
        return $this->depths[$id] ?? 0;
    }

    /** @return list<TreeNode> */
    public function children(?string $parentId): array
    {
        return array_map(fn (string $id): TreeNode => $this->byId[$id], $this->children[$parentId ?? ''] ?? []);
    }

    /**
     * Конверты в порядке показа.
     *
     * @return list<TreeNode>
     */
    public function envelopes(bool $withArchived = false): array
    {
        return array_values(array_filter(
            $this->nodes,
            static fn (TreeNode $node): bool => $node->isEnvelope() && ($withArchived || !$node->archived),
        ));
    }

    /**
     * Названия групп от корня до узла, без самого узла.
     *
     * @return list<string>
     */
    public function path(string $id): array
    {
        $path = [];
        $cursor = $this->byId[$id]->parentId ?? null;
        while ($cursor !== null) {
            array_unshift($path, $this->byId[$cursor]->name);
            $cursor = $this->byId[$cursor]->parentId;
        }

        return $path;
    }

    /**
     * Итоги по каждому узлу. Деньги конверта входят в итог каждой группы над ним ровно один раз.
     *
     * @return array<string, NodeTotals>
     */
    public function totals(BudgetState $state): array
    {
        $totals = [];
        foreach ($this->nodes as $node) {
            $totals[$node->id] = NodeTotals::zero();
        }
        foreach ($this->nodes as $node) {
            $envelope = $node->isEnvelope() ? $state->envelope($node->id) : null;
            if (!$envelope instanceof EnvelopeState) {
                continue;
            }
            $own = NodeTotals::of($envelope->cash, $envelope->bank);
            $cursor = $node->id;
            while ($cursor !== null) {
                $totals[$cursor] = $totals[$cursor]->plus($own);
                $cursor = $this->byId[$cursor]->parentId;
            }
        }

        return $totals;
    }

    /** Итог всего бюджета: сумма конвертов, без повторного счёта групп. */
    public function grandTotal(BudgetState $state): NodeTotals
    {
        $total = NodeTotals::zero();
        foreach ($this->envelopes(withArchived: true) as $node) {
            $envelope = $state->envelope($node->id);
            if ($envelope !== null) {
                $total = $total->plus(NodeTotals::of($envelope->cash, $envelope->bank));
            }
        }

        return $total;
    }

    /**
     * Проверяет переход от прежнего дерева к этому, когда в бюджете уже есть деньги и документы.
     *
     * @param array<string, true> $usedIds конверты, которые встречались в документах
     * @return list<TreeError>
     */
    public function changeErrors(
        self $old,
        array $usedIds,
        BudgetState $state,
        bool $hasDocuments,
        ?string $oldMain,
        ?string $newMain,
    ): array {
        $errors = [];
        $holdsMoney = static function (string $id) use ($state): bool {
            $envelope = $state->envelope($id);

            return $envelope !== null && !$envelope->canBeArchived();
        };

        foreach ($old->nodes as $before) {
            $after = $this->node($before->id);
            if ($after === null) {
                // Удалить можно только конверт, которого нет ни в одном документе и в котором нет денег.
                if ($before->isEnvelope() && (isset($usedIds[$before->id]) || $holdsMoney($before->id))) {
                    $errors[] = new TreeError(TreeErrorCode::UsedEnvelopeRemoved, $before->id);
                }
                continue;
            }
            if ($after->kind !== $before->kind) {
                $errors[] = new TreeError(TreeErrorCode::KindChanged, $before->id);
                continue;
            }
            // Вид конверта после первого документа не меняется: иначе прошлые отчёты изменили бы смысл.
            if ($before->isEnvelope() && isset($usedIds[$before->id]) && $after->type !== $before->type) {
                $errors[] = new TreeError(TreeErrorCode::TypeChanged, $before->id);
            }
        }

        foreach ($this->nodes as $node) {
            if ($node->isEnvelope() && $node->archived && $holdsMoney($node->id)) {
                $errors[] = new TreeError(TreeErrorCode::ArchivedWithBalance, $node->id);
            }
        }

        if ($newMain !== null) {
            $main = $this->node($newMain);
            if ($main === null || !$main->isEnvelope() || $main->archived) {
                $errors[] = new TreeError(TreeErrorCode::MainNotActiveEnvelope, $newMain);
            }
        }
        // Основной конверт после первого документа не меняется: его банковский остаток — это основной счёт.
        if ($hasDocuments && $oldMain !== null && $newMain !== $oldMain) {
            $errors[] = new TreeError(TreeErrorCode::MainChanged, $oldMain);
        }

        return $errors;
    }
}

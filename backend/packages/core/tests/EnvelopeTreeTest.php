<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeState;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\PlaceBalance;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Tree\EnvelopeTree;
use BudgetPlan\Core\Tree\NodeKind;
use BudgetPlan\Core\Tree\TreeError;
use BudgetPlan\Core\Tree\TreeErrorCode;
use BudgetPlan\Core\Tree\TreeNode;
use PHPUnit\Framework\TestCase;

/** Дерево групп и конвертов (R03). Названия и суммы вымышлены. */
final class EnvelopeTreeTest extends TestCase
{
    private static function group(string $id, ?string $parent = null, ?string $name = null): TreeNode
    {
        return new TreeNode($id, NodeKind::Group, $name ?? 'Группа ' . $id, $parent);
    }

    private static function envelope(
        string $id,
        ?string $parent = null,
        EnvelopeType $type = EnvelopeType::Current,
        bool $archived = false,
        ?string $name = null,
    ): TreeNode {
        return new TreeNode($id, NodeKind::Envelope, $name ?? 'Конверт ' . $id, $parent, $type, $archived);
    }

    /** @param list<TreeNode> $nodes */
    private static function tree(array $nodes): EnvelopeTree
    {
        [$tree, $errors] = EnvelopeTree::build($nodes);
        self::assertSame([], $errors);
        self::assertNotNull($tree);

        return $tree;
    }

    /**
     * @param list<TreeNode> $nodes
     * @return list<string>
     */
    private static function buildErrors(array $nodes): array
    {
        [$tree, $errors] = EnvelopeTree::build($nodes);
        self::assertNull($tree);

        return array_map(static fn (TreeError $e): string => $e->code->value . ':' . ($e->nodeId ?? ''), $errors);
    }

    private static function balance(int $plan, ?int $exact = null): PlaceBalance
    {
        return new PlaceBalance(Money::ofRubles($plan), Money::ofRubles($exact ?? $plan));
    }

    /** @param array<string, array{int, int}> $money конверт => [наличные, банк] */
    private static function state(array $money, ?string $main = null): BudgetState
    {
        $envelopes = [];
        foreach ($money as $id => [$cash, $bank]) {
            $envelopes[] = new EnvelopeState((string) $id, EnvelopeType::Current, self::balance($cash), self::balance($bank));
        }

        return new BudgetState($envelopes, $main, null);
    }

    public function testThreeLevelsKeepTheOwnersOrder(): void
    {
        $tree = self::tree([
            self::envelope('food'),
            self::group('home'),
            self::group('repair', 'home'),
            self::envelope('tools', 'repair'),
            self::envelope('paint', 'repair'),
            self::envelope('rent', 'home'),
            self::envelope('trip', null, EnvelopeType::Future),
        ]);

        self::assertSame(
            ['food', 'home', 'repair', 'tools', 'paint', 'rent', 'trip'],
            array_map(static fn (TreeNode $n): string => $n->id, $tree->nodes),
        );
        self::assertSame([0, 0, 1, 2, 2, 1, 0], array_map(fn (TreeNode $n): int => $tree->depth($n->id), $tree->nodes));
        self::assertSame(['Группа home', 'Группа repair'], $tree->path('tools'));
        self::assertSame([], $tree->path('food'));
        self::assertSame(['repair', 'rent'], array_map(static fn (TreeNode $n): string => $n->id, $tree->children('home')));
        self::assertSame(
            ['food', 'tools', 'paint', 'rent', 'trip'],
            array_map(static fn (TreeNode $n): string => $n->id, $tree->envelopes()),
        );
    }

    public function testNodesGivenOutOfOrderAreShownGroupFirstThenItsContent(): void
    {
        $tree = self::tree([
            self::envelope('b', 'g'),
            self::envelope('a'),
            self::group('g'),
            self::envelope('c', 'g'),
        ]);

        self::assertSame(['a', 'g', 'b', 'c'], array_map(static fn (TreeNode $n): string => $n->id, $tree->nodes));
    }

    public function testDeepNestingIsAllowed(): void
    {
        $nodes = [];
        for ($level = 0; $level < 30; $level++) {
            $nodes[] = self::group('g' . $level, $level === 0 ? null : 'g' . ($level - 1));
        }
        $nodes[] = self::envelope('leaf', 'g29');
        $tree = self::tree($nodes);

        self::assertSame(30, $tree->depth('leaf'));
        self::assertCount(30, $tree->path('leaf'));
        $totals = $tree->totals(self::state(['leaf' => [1000, 500]]));
        self::assertSame(150_000, $totals['g0']->plan()->kopecks);
        self::assertSame(150_000, $totals['g29']->plan()->kopecks);
    }

    public function testCyclesAreRejected(): void
    {
        self::assertSame(['cycle:a'], self::buildErrors([self::group('a', 'a')]));
        self::assertEqualsCanonicalizing(
            ['cycle:a', 'cycle:b', 'cycle:c'],
            self::buildErrors([self::group('a', 'c'), self::group('b', 'a'), self::group('c', 'b'), self::envelope('x')]),
        );
        // Узел под циклом сам в цикле не состоит, но дерево всё равно не собирается.
        self::assertContains('cycle:a', self::buildErrors([self::group('a', 'b'), self::group('b', 'a'), self::envelope('x', 'a')]));
    }

    public function testStructureErrors(): void
    {
        self::assertSame(['unknown_parent:x'], self::buildErrors([self::envelope('x', 'nowhere')]));
        self::assertSame(['parent_not_group:y'], self::buildErrors([self::envelope('x'), self::envelope('y', 'x')]));
        self::assertSame(['duplicate_id:x'], self::buildErrors([self::envelope('x'), self::group('x')]));
        self::assertSame(['bad_id:has space'], self::buildErrors([self::envelope('has space')]));
        self::assertSame(['empty_name:x'], self::buildErrors([self::envelope('x', name: '   ')]));
        self::assertSame(['name_too_long:x'], self::buildErrors([self::envelope('x', name: str_repeat('я', 81))]));
        self::assertSame(['type_required:x'], self::buildErrors([new TreeNode('x', NodeKind::Envelope, 'Без вида')]));
        self::assertSame(
            ['type_not_allowed:g'],
            self::buildErrors([new TreeNode('g', NodeKind::Group, 'Группа', null, EnvelopeType::Reserve)]),
        );
        self::assertSame(['group_archived:g'], self::buildErrors([new TreeNode('g', NodeKind::Group, 'Группа', archived: true)]));
        // Одинаковые названия мешают только у соседей.
        self::assertSame(
            ['duplicate_name:b'],
            self::buildErrors([self::envelope('a', name: 'Еда'), self::envelope('b', name: ' еда ')]),
        );
        self::tree([self::group('g'), self::envelope('a', name: 'Еда'), self::envelope('b', 'g', name: 'Еда')]);
        self::assertSame(80, mb_strlen(self::tree([self::envelope('x', name: str_repeat('я', 80))])->node('x')->name));
    }

    public function testTooManyNodes(): void
    {
        $nodes = [];
        for ($i = 0; $i <= EnvelopeTree::MAX_NODES; $i++) {
            $nodes[] = self::envelope('e' . $i);
        }

        self::assertSame(['too_many_nodes:'], self::buildErrors($nodes));
    }

    public function testGroupTotalsCountEveryEnvelopeOnce(): void
    {
        $tree = self::tree([
            self::envelope('food'),
            self::group('home'),
            self::group('repair', 'home'),
            self::envelope('tools', 'repair'),
            self::envelope('paint', 'repair'),
            self::envelope('rent', 'home'),
            self::group('empty'),
        ]);
        $state = new BudgetState([
            new EnvelopeState('food', EnvelopeType::Current, self::balance(3000), self::balance(20000, 19800)),
            new EnvelopeState('tools', EnvelopeType::Future, self::balance(1000), self::balance(500, 300)),
            new EnvelopeState('paint', EnvelopeType::Future, self::balance(2500), self::balance(0)),
            new EnvelopeState('rent', EnvelopeType::Current, self::balance(0), self::balance(15000)),
        ], 'food', null);

        $totals = $tree->totals($state);

        self::assertSame(3500_00, $totals['repair']->cashPlan->kopecks);
        self::assertSame(500_00, $totals['repair']->bankPlan->kopecks);
        self::assertSame(300_00, $totals['repair']->bankExact->kopecks);
        self::assertSame(3500_00, $totals['home']->cashPlan->kopecks);
        self::assertSame(15500_00, $totals['home']->bankPlan->kopecks);
        self::assertSame(0, $totals['empty']->plan()->kopecks);
        self::assertSame(1500_00, $totals['tools']->plan()->kopecks);

        // Итог бюджета равен сумме корневых узлов и сумме конвертов: группы не считаются второй раз.
        $roots = $totals['food']->plus($totals['home'])->plus($totals['empty']);
        $grand = $tree->grandTotal($state);
        self::assertSame(42000_00, $grand->plan()->kopecks);
        self::assertSame(41600_00, $grand->exact()->kopecks);
        self::assertEquals($grand, $roots);
        self::assertSame(6500_00, $grand->cashPlan->kopecks);
        self::assertSame(35500_00, $grand->bankPlan->kopecks);
    }

    public function testEnvelopeWithMoneyInAnyPlaceCannotBeArchived(): void
    {
        $old = self::tree([self::envelope('cash'), self::envelope('bank'), self::envelope('small'), self::envelope('empty')]);
        $state = new BudgetState([
            new EnvelopeState('cash', EnvelopeType::Current, self::balance(500), self::balance(0)),
            new EnvelopeState('bank', EnvelopeType::Current, self::balance(0), self::balance(500)),
            // По плану ноль, но точный остаток есть: конверт не пуст.
            new EnvelopeState('small', EnvelopeType::Current, self::balance(0), new PlaceBalance(Money::zero(), Money::ofKopecks(20_00))),
            new EnvelopeState('empty', EnvelopeType::Current, self::balance(0), self::balance(0)),
        ], null, null);
        $new = self::tree([
            self::envelope('cash', archived: true),
            self::envelope('bank', archived: true),
            self::envelope('small', archived: true),
            self::envelope('empty', archived: true),
        ]);

        $errors = $new->changeErrors($old, [], $state, true, null, null);

        self::assertSame(
            ['archived_with_balance:cash', 'archived_with_balance:bank', 'archived_with_balance:small'],
            array_map(static fn (TreeError $e): string => $e->code->value . ':' . $e->nodeId, $errors),
        );
        // Архивный конверт не попадает на новый лист, но остаётся в дереве и возвращается из архива.
        self::assertSame([], array_map(static fn (TreeNode $n): string => $n->id, $new->envelopes()));
        self::assertCount(4, $new->envelopes(withArchived: true));
        self::assertSame([], $old->changeErrors($new, ['empty' => true], $state, true, null, null));
    }

    public function testUsedEnvelopeKeepsItsTypeAndCannotBeRemoved(): void
    {
        $old = self::tree([self::envelope('used'), self::envelope('fresh'), self::group('g'), self::envelope('rich')]);
        $state = self::state(['rich' => [500, 0]]);
        $used = ['used' => true];

        $removed = self::tree([self::group('g')]);
        self::assertSame(
            ['used_envelope_removed:used', 'used_envelope_removed:rich'],
            array_map(
                static fn (TreeError $e): string => $e->code->value . ':' . $e->nodeId,
                $removed->changeErrors($old, $used, $state, true, null, null),
            ),
        );

        $retyped = self::tree([
            self::envelope('used', type: EnvelopeType::Savings),
            self::envelope('fresh', type: EnvelopeType::Savings),
            self::group('g'),
            self::envelope('rich'),
        ]);
        self::assertSame(
            ['type_changed:used'],
            array_map(
                static fn (TreeError $e): string => $e->code->value . ':' . $e->nodeId,
                $retyped->changeErrors($old, $used, $state, true, null, null),
            ),
        );

        $swapped = self::tree([self::envelope('used'), self::envelope('fresh'), self::envelope('g'), self::envelope('rich')]);
        self::assertSame(
            [TreeErrorCode::KindChanged],
            array_map(static fn (TreeError $e): TreeErrorCode => $e->code, $swapped->changeErrors($old, $used, $state, true, null, null)),
        );

        // Переименование, перенос в группу и новый порядок разрешены всегда.
        $moved = self::tree([
            self::group('g'),
            self::envelope('rich', 'g', name: 'Новое имя'),
            self::envelope('used', 'g'),
            self::envelope('fresh'),
        ]);
        self::assertSame([], $moved->changeErrors($old, $used, $state, true, null, null));
    }

    public function testMainEnvelopeRules(): void
    {
        $tree = self::tree([self::envelope('a'), self::envelope('b'), self::envelope('old', archived: true), self::group('g')]);
        $state = self::state([]);
        $codes = static fn (array $errors): array => array_map(static fn (TreeError $e): string => $e->code->value, $errors);

        // До первого документа основной конверт выбирается свободно.
        self::assertSame([], $tree->changeErrors($tree, [], $state, false, 'a', 'b'));
        self::assertSame([], $tree->changeErrors($tree, [], $state, false, 'a', null));
        // Основным может быть только действующий конверт.
        self::assertSame(['main_not_active_envelope'], $codes($tree->changeErrors($tree, [], $state, false, null, 'g')));
        self::assertSame(['main_not_active_envelope'], $codes($tree->changeErrors($tree, [], $state, false, null, 'old')));
        self::assertSame(['main_not_active_envelope'], $codes($tree->changeErrors($tree, [], $state, false, null, 'nope')));
        // После первого документа он не меняется. Назначить его впервые можно: банковских денег ещё не было.
        self::assertSame(['main_changed'], $codes($tree->changeErrors($tree, [], $state, true, 'a', 'b')));
        self::assertSame(['main_changed'], $codes($tree->changeErrors($tree, [], $state, true, 'a', null)));
        self::assertSame([], $tree->changeErrors($tree, [], $state, true, null, 'b'));
        self::assertSame([], $tree->changeErrors($tree, [], $state, true, 'a', 'a'));
    }
}

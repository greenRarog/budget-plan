<?php

namespace App\Ledger;

use App\Models\User;
use App\Vault\BudgetVault;
use App\Vault\OpenBudget;
use App\Vault\StateConflict;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Codec\LedgerCodec;
use BudgetPlan\Core\Tree\EnvelopeTree;
use BudgetPlan\Core\Tree\NodeKind;
use BudgetPlan\Core\Tree\NodeTotals;
use BudgetPlan\Core\Tree\TreeError;
use BudgetPlan\Core\Tree\TreeNode;

/** Дерево конвертов владельца и сводка бюджета для главной страницы. */
final class TreeService
{
    public function __construct(private readonly BudgetVault $vault)
    {
    }

    /** @return array<string, mixed> */
    public function summary(User $user): array
    {
        $open = $this->vault->open($user);

        return self::view(BudgetData::fromArray($open->state), $open->stateVersion);
    }

    /**
     * Сохраняет дерево целиком: названия, вложенность, порядок, архив и основной конверт.
     *
     * @param list<array<string, mixed>> $nodes
     * @return array<string, mixed>
     */
    public function replace(User $user, array $nodes, ?string $mainEnvelopeId, int $stateVersion): array
    {
        return $this->vault->transaction($user, function (OpenBudget $open) use ($nodes, $mainEnvelopeId, $stateVersion): array {
            if ($open->stateVersion !== $stateVersion) {
                throw new StateConflict();
            }
            $data = BudgetData::fromArray($open->state);
            [$tree, $errors] = EnvelopeTree::build(array_map(static fn (array $node): TreeNode => new TreeNode(
                $node['id'],
                NodeKind::from($node['kind']),
                $node['name'],
                $node['parentId'] ?? null,
                isset($node['type']) ? EnvelopeType::from($node['type']) : null,
                (bool) ($node['archived'] ?? false),
            ), $nodes));
            if ($tree !== null) {
                // Остатки считаются по всем конвертам прежнего дерева: правила смотрят на деньги, а не на архив.
                $errors = $tree->changeErrors(
                    $data->tree,
                    $data->used,
                    LedgerCodec::state($data->tree, $data->ledger['balances'], null, null),
                    $data->documentCount() > 0,
                    $data->mainEnvelopeId,
                    $mainEnvelopeId,
                );
            }
            if ($tree === null || $errors !== []) {
                throw new TreeRejected(array_map(
                    static fn (TreeError $error): array => ['code' => $error->code->value, 'nodeId' => $error->nodeId],
                    $errors,
                ));
            }

            $data->tree = $tree;
            $data->mainEnvelopeId = $mainEnvelopeId;
            // Привычные суммы удалённых конвертов больше не нужны.
            $data->ledger['habits'] = array_filter(
                $data->ledger['habits'],
                static fn (string $id): bool => $tree->node($id) !== null,
                ARRAY_FILTER_USE_KEY,
            );
            $saved = $this->vault->save($open, $data->toArray());

            return self::view($data, $saved->stateVersion);
        });
    }

    /** @return array<string, mixed> */
    public static function view(BudgetData $data, int $stateVersion): array
    {
        $state = $data->budgetState();
        $totals = $data->tree->totals($state);
        $money = static fn (NodeTotals $total): array => [
            'cashPlan' => $total->cashPlan->kopecks,
            'cashExact' => $total->cashExact->kopecks,
            'bankPlan' => $total->bankPlan->kopecks,
            'bankExact' => $total->bankExact->kopecks,
        ];

        $nodes = [];
        foreach ($data->tree->nodes as $node) {
            $envelope = $node->isEnvelope() ? $state->envelope($node->id) : null;
            $nodes[] = [
                'id' => $node->id,
                'kind' => $node->kind->value,
                'name' => $node->name,
                'parentId' => $node->parentId,
                'type' => $node->type?->value,
                'archived' => $node->archived,
                'depth' => $data->tree->depth($node->id),
                'used' => isset($data->used[$node->id]),
                'totals' => $money($totals[$node->id]),
                'cashReconciledOn' => $envelope?->cash->reconciledOn?->iso,
                'bankReconciledOn' => $envelope?->bank->reconciledOn?->iso,
            ];
        }

        return [
            'stateVersion' => $stateVersion,
            'settings' => $data->settings,
            'today' => now($data->settings['timezone'])->format('Y-m-d'),
            'tree' => $nodes,
            'mainEnvelopeId' => $data->mainEnvelopeId,
            'total' => $money($data->tree->grandTotal($state)),
            'documents' => [
                'count' => $data->documentCount(),
                'lastDate' => $data->ledger['lastDocumentDate'],
            ],
            'habits' => (object) $data->ledger['habits'],
            'sources' => $data->ledger['sources'],
            'purposes' => $data->ledger['purposes'],
        ];
    }
}

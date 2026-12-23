<?php

namespace App\Http\Controllers;

use App\Ledger\BudgetData;
use App\Ledger\TreeService;
use App\Vault\BudgetVault;
use App\Vault\StateConflict;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Tree\EnvelopeTree;
use BudgetPlan\Core\Tree\NodeKind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Бюджет владельца. Чей бюджет открыть, определяет только сессия: идентификаторов в адресах нет (F25). */
final class BudgetController extends Controller
{
    public function show(Request $request, TreeService $trees): JsonResponse
    {
        return response()->json($trees->summary($request->user()));
    }

    public function updateSettings(Request $request, BudgetVault $vault): JsonResponse
    {
        $data = $request->validate([
            'stateVersion' => ['required', 'integer', 'min:1'],
            'timezone' => ['required', 'string', 'timezone:all'],
            'atmDenominations' => ['required', 'array', 'min:1', 'max:' . count(BudgetData::allNotes())],
            'atmDenominations.*' => ['integer', 'distinct', Rule::in(BudgetData::allNotes())],
        ]);

        return response()->json($vault->transaction($request->user(), function ($open) use ($data, $vault): array {
            if ($open->stateVersion !== $data['stateVersion']) {
                throw new StateConflict();
            }
            $denominations = array_map(intval(...), $data['atmDenominations']);
            rsort($denominations);
            $budget = BudgetData::fromArray($open->state);
            $budget->settings = ['timezone' => $data['timezone'], 'atmDenominations' => $denominations];
            $saved = $vault->save($open, $budget->toArray());

            return TreeService::view($budget, $saved->stateVersion);
        }));
    }

    public function updateTree(Request $request, TreeService $trees): JsonResponse
    {
        $data = $request->validate([
            'stateVersion' => ['required', 'integer', 'min:1'],
            'mainEnvelopeId' => ['nullable', 'string', 'max:40'],
            'nodes' => ['present', 'array', 'max:' . EnvelopeTree::MAX_NODES],
            'nodes.*.id' => ['required', 'string', 'max:40'],
            'nodes.*.kind' => ['required', Rule::enum(NodeKind::class)],
            'nodes.*.name' => ['present', 'nullable', 'string', 'max:200'],
            'nodes.*.parentId' => ['nullable', 'string', 'max:40'],
            'nodes.*.type' => ['nullable', Rule::enum(EnvelopeType::class)],
            'nodes.*.archived' => ['sometimes', 'boolean'],
        ]);
        $nodes = array_map(static fn (array $node): array => [...$node, 'name' => (string) ($node['name'] ?? '')], $data['nodes']);

        return response()->json(
            $trees->replace($request->user(), array_values($nodes), $data['mainEnvelopeId'] ?? null, $data['stateVersion']),
        );
    }
}

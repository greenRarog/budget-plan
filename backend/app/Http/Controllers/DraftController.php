<?php

namespace App\Http\Controllers;

use App\Vault\BudgetVault;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Черновик незаконченного документа. Хранится на сервере в зашифрованном виде:
 * в хранилищах браузера финансовых данных нет. Содержимое черновика сервер не разбирает.
 */
final class DraftController extends Controller
{
    public const string KIND = 'draft';
    private const int MAX_BYTES = 200_000;

    public function show(Request $request, BudgetVault $vault): JsonResponse
    {
        $open = $vault->open($request->user());
        $row = DB::table('drafts')->where('budget_id', $open->budgetId)->first();
        if ($row === null) {
            return response()->json(['draft' => null]);
        }

        return response()->json(['draft' => $vault->unseal($open, self::KIND, (int) $row->version, $row->record)['draft']]);
    }

    public function update(Request $request, BudgetVault $vault): JsonResponse
    {
        $data = $request->validate(['draft' => ['required', 'array']]);
        if (strlen((string) json_encode($data['draft'])) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['draft' => ['Черновик слишком велик.']]);
        }

        return response()->json($vault->transaction($request->user(), function ($open) use ($data, $vault): array {
            $version = (int) DB::table('drafts')->where('budget_id', $open->budgetId)->value('version') + 1;
            DB::table('drafts')->upsert([
                'budget_id' => $open->budgetId,
                'version' => $version,
                'record' => $vault->seal($open, self::KIND, $version, ['draft' => $data['draft']]),
                'created_at' => now(),
                'updated_at' => now(),
            ], ['budget_id'], ['version', 'record', 'updated_at']);

            return ['saved' => true];
        }));
    }

    public function destroy(Request $request, BudgetVault $vault): JsonResponse
    {
        $open = $vault->open($request->user());
        DB::table('drafts')->where('budget_id', $open->budgetId)->delete();

        return response()->json(['saved' => true]);
    }
}

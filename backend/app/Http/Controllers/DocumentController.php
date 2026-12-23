<?php

namespace App\Http\Controllers;

use App\Ledger\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Документы бюджета владельца из сессии. Номер документа действует только внутри его бюджета. */
final class DocumentController extends Controller
{
    public function index(Request $request, DocumentService $documents): JsonResponse
    {
        return response()->json(['documents' => $documents->history($request->user())]);
    }

    public function show(Request $request, DocumentService $documents, int $number): JsonResponse
    {
        return response()->json($documents->show($request->user(), $number));
    }

    /** Расчёт без записи: показывает итоги, нарушения и список действий до фиксации. */
    public function preview(Request $request, DocumentService $documents): JsonResponse
    {
        $data = $request->validate([
            'form' => ['present', 'array'],
            'replaces' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($documents->preview($request->user(), $data['form'], $data['replaces'] ?? null));
    }

    public function store(Request $request, DocumentService $documents): JsonResponse
    {
        $data = $this->commitData($request);
        $result = $documents->commit($request->user(), $data['form'], $data['stateVersion'], $data['requestKey']);

        return response()->json($result, $result['repeated'] ? 200 : 201);
    }

    public function update(Request $request, DocumentService $documents, int $number): JsonResponse
    {
        $data = $this->commitData($request);

        return response()->json(
            $documents->replace($request->user(), $number, $data['form'], $data['stateVersion'], $data['requestKey']),
        );
    }

    public function destroy(Request $request, DocumentService $documents, int $number): JsonResponse
    {
        $data = $request->validate([
            'stateVersion' => ['required', 'integer', 'min:1'],
            'requestKey' => ['required', 'uuid'],
        ]);

        return response()->json($documents->delete($request->user(), $number, $data['stateVersion'], $data['requestKey']));
    }

    /** @return array{form: array<mixed>, stateVersion: int, requestKey: string} */
    private function commitData(Request $request): array
    {
        return $request->validate([
            'form' => ['present', 'array'],
            'stateVersion' => ['required', 'integer', 'min:1'],
            'requestKey' => ['required', 'uuid'],
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Ledger\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Отчёты по бюджету владельца из сессии. Только чтение. */
final class ReportController extends Controller
{
    public function dashboard(Request $request, ReportService $reports): JsonResponse
    {
        return response()->json($reports->dashboard($request->user()));
    }

    /** Дайджест за месяц, квартал, год или всё время. Произвольного периода нет (R10). */
    public function digest(Request $request, ReportService $reports): JsonResponse
    {
        return response()->json($reports->digest($request->user(), ...self::period($request)));
    }

    /**
     * Период из запроса: вид, год и номер месяца или квартала. Границы дат клиент не передаёт.
     *
     * @return array{0: 'month'|'quarter'|'year'|'all', 1: ?int, 2: ?int}
     */
    public static function period(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(ReportService::KINDS)],
            'year' => ['exclude_if:kind,all', 'required', 'integer', 'between:2000,2100'],
            'index' => [
                'exclude_unless:kind,month,quarter',
                'required',
                'integer',
                'min:1',
                Rule::when($request->query('kind') === 'quarter', ['max:4'], ['max:12']),
            ],
        ]);

        return [
            $data['kind'],
            isset($data['year']) ? (int) $data['year'] : null,
            isset($data['index']) ? (int) $data['index'] : null,
        ];
    }
}

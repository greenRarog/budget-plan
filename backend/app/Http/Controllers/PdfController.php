<?php

namespace App\Http\Controllers;

use App\Pdf\PdfFile;
use App\Pdf\PdfService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * PDF по бюджету владельца из сессии (R11). Только чтение: файл собирается в памяти
 * и сразу отдаётся, сервер его не хранит. Запрет кеширования ставит общий обработчик ответов.
 */
final class PdfController extends Controller
{
    public function sheet(Request $request, PdfService $pdf, int $number): Response
    {
        return self::send($pdf->sheet($request->user(), $number));
    }

    public function digest(Request $request, PdfService $pdf): Response
    {
        return self::send($pdf->digest($request->user(), ...ReportController::period($request)));
    }

    public function blank(Request $request, PdfService $pdf): Response
    {
        return self::send($pdf->blank($request->user()));
    }

    private static function send(PdfFile $file): Response
    {
        return response($file->bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $file->name . '"',
            'Content-Length' => (string) strlen($file->bytes),
        ]);
    }
}

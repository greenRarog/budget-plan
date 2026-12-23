<?php

namespace App\Pdf;

use App\Ledger\DocumentService;
use App\Ledger\ReportService;
use App\Ledger\TreeService;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * PDF листа, отчёта за период и пустого бланка (R11).
 *
 * Файл собирается по запросу из тех же данных, что показывает экран: лист — из своего снимка
 * с названиями на день фиксации, отчёт — из расчёта отчётов, бланк — из действующих конвертов.
 * Ничего не сохраняется: ни в базе, ни на диске.
 */
final class PdfService
{
    /** Запасные пустые строки бланка: новую статью можно вписать от руки. */
    public const int SPARE_ROWS = 5;

    public function __construct(
        private readonly DocumentService $documents,
        private readonly ReportService $reports,
        private readonly TreeService $trees,
        private readonly PdfRenderer $renderer,
    ) {
    }

    public function sheet(User $user, int $number): PdfFile
    {
        [$stored, $settings] = $this->documents->read($user, $number);
        $view = SheetView::build($stored, $settings['timezone']);

        return new PdfFile(
            sprintf('list-%d-%s.pdf', $number, $stored['document']['date']),
            $this->renderer->render(
                view('pdf.sheet', $view)->render(),
                'Лист бюджета',
                'landscape',
                'Лист № ' . $number . ' от ' . Text::date($stored['document']['date']),
            ),
        );
    }

    /** @param 'month'|'quarter'|'year'|'all' $kind */
    public function digest(User $user, string $kind, ?int $year, ?int $index): PdfFile
    {
        $digest = $this->reports->digest($user, $kind, $year, $index);
        $view = DigestView::build($digest);
        $name = match ($kind) {
            'month' => sprintf('otchet-%04d-%02d.pdf', $year, $index),
            'quarter' => sprintf('otchet-%04d-kv%d.pdf', $year, $index),
            'year' => sprintf('otchet-%04d.pdf', $year),
            'all' => 'otchet-vse-vremya.pdf',
        };

        return new PdfFile(
            $name,
            $this->renderer->render(view('pdf.digest', $view)->render(), 'Отчёт по бюджету', 'portrait', 'Отчёт: ' . $view['period']),
        );
    }

    public function blank(User $user): PdfFile
    {
        $summary = $this->trees->summary($user);
        $lines = [];
        // Группа печатается, только если под ней есть действующий конверт.
        $alive = [];
        $parents = array_column($summary['tree'], 'parentId', 'id');
        foreach ($summary['tree'] as $node) {
            if ($node['kind'] === 'envelope' && !$node['archived']) {
                for ($id = $node['id']; $id !== null; $id = $parents[$id] ?? null) {
                    $alive[$id] = true;
                }
            }
        }
        foreach ($summary['tree'] as $node) {
            if (isset($alive[$node['id']])) {
                $lines[] = [
                    'group' => $node['kind'] === 'group',
                    'name' => $node['name'],
                    'depth' => $node['depth'],
                    'main' => $node['id'] === $summary['mainEnvelopeId'],
                ];
            }
        }

        return new PdfFile(
            'blank.pdf',
            $this->renderer->render(
                view('pdf.blank', ['lines' => $lines, 'spare' => self::SPARE_ROWS])->render(),
                'Пустой бланк листа',
                'landscape',
                'Пустой бланк',
            ),
        );
    }

    /** Время записи в часовом поясе бюджета: «05.11.2026 в 14:32». */
    public static function moment(string $iso, string $timezone): string
    {
        return CarbonImmutable::parse($iso)->setTimezone($timezone)->format('d.m.Y в H:i');
    }
}

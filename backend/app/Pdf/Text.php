<?php

namespace App\Pdf;

/**
 * Русские тексты для PDF: суммы, даты, периоды, купюры, шаги списка действий.
 *
 * Записаны так же, как на экране. Совпадение проверяется общей таблицей примеров
 * spec/print-text.json: по ней проходят и этот класс, и тексты интерфейса.
 */
final class Text
{
    public const array DOCUMENT = [
        'initial' => 'Начальная ревизия',
        'full' => 'Полная раскладка',
        'quick' => 'Быстрое пополнение',
        'revision' => 'Ревизия',
    ];

    public const array ENVELOPE_TYPE = [
        'current' => 'текущие расходы',
        'future' => 'будущие расходы',
        'reserve' => 'резерв',
        'savings' => 'накопления',
    ];

    public const array PLACE = ['cash' => 'наличные', 'bank' => 'банк'];

    public const array WITHDRAWAL = ['storage' => 'на хранение', 'target_expense' => 'целевой расход'];

    public const array RECEIPT = ['income' => 'доход', 'storage_return' => 'возврат из хранения'];

    private const string NBSP = "\u{00a0}";

    private const array MONTHS = [
        'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
        'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь',
    ];

    private const array MONTHS_GENITIVE = [
        'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
        'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря',
    ];

    private const array NOTE_ISSUES = [
        'released_notes_assumed' => 'купюры, которые вынимаются, не названы: принят набор от крупных к мелким.',
        'released_notes_mismatch' => 'названные купюры не дают нужной суммы: принят набор от крупных к мелким.',
        'receipt_notes_assumed' => 'купюры наличного поступления не названы: принят набор от крупных к мелким.',
        'receipt_notes_mismatch' => 'названные купюры поступления не дают его суммы: принят набор от крупных к мелким.',
        'exchange_needed' => 'Банкомат не выдаёт нужные купюры: часть суммы придётся разменять.',
        'atm_amount_unavailable' => 'Сумму снятия не набрать купюрами, которые выдаёт банкомат.',
        'small_change' => 'В листе есть суммы не кратные 500 ₽: мелочь перекладывается вручную.',
    ];

    /** Сумма из копеек: тройки цифр через неразрывный пробел, копейки только когда они есть. */
    public static function money(int $kopecks): string
    {
        $absolute = abs($kopecks);
        $text = self::grouped(intdiv($absolute, 100));
        if ($absolute % 100 !== 0) {
            $text .= ',' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
        }

        return $kopecks < 0 ? "\u{2212}" . $text : $text;
    }

    public static function rubles(int $kopecks): string
    {
        return self::money($kopecks) . self::NBSP . '₽';
    }

    /** Сумма со знаком для строк баланса: «+65 000 ₽», «−4 000 ₽». */
    public static function signed(int $kopecks): string
    {
        return ($kopecks > 0 ? '+' : '') . self::rubles($kopecks);
    }

    /** Сумма по плану; точная показана рядом, только когда отличается. */
    public static function amount(int $plan, ?int $exact = null): string
    {
        return self::money($plan) . ($exact !== null && $exact !== $plan ? ' точно ' . self::money($exact) : '');
    }

    /** «05.11.2026» из «2026-11-05». */
    public static function date(string $iso): string
    {
        [$year, $month, $day] = explode('-', $iso);

        return "$day.$month.$year";
    }

    /** «5 ноября» или «5 ноября 2026». */
    public static function day(string $iso, bool $withYear = false): string
    {
        [$year, $month, $day] = array_map(intval(...), explode('-', $iso));

        return $day . ' ' . self::MONTHS_GENITIVE[$month - 1] . ($withYear ? ' ' . $year : '');
    }

    /** Отрезок между сверками: «10 октября – 5 ноября 2026». Годы пишутся оба, если они разные. */
    public static function stretch(string $from, string $to): string
    {
        $sameYear = substr($from, 0, 4) === substr($to, 0, 4);

        return self::day($from, !$sameYear) . self::NBSP . '–' . self::NBSP . self::day($to, true);
    }

    public static function period(string $kind, ?int $year, ?int $index): string
    {
        return match ($kind) {
            'month' => self::MONTHS[(int) $index - 1] . ' ' . $year,
            'quarter' => $index . ' квартал ' . $year,
            'year' => $year . ' год',
            default => 'Всё время',
        };
    }

    /**
     * Купюры словами: «5 000 × 2, 500 × 1». Пустой набор — пустая строка.
     *
     * @param array<int|string, int>|null $notes номинал => число купюр
     */
    public static function notes(?array $notes): string
    {
        $present = array_filter($notes ?? [], static fn (int $count): bool => $count > 0);
        krsort($present, SORT_NUMERIC);
        $parts = [];
        foreach ($present as $value => $count) {
            $parts[] = self::grouped((int) $value) . ' × ' . $count;
        }

        return implode(', ', $parts);
    }

    /**
     * Шаг списка действий: что сделать руками. Сумма по плану, а если на деле она другая — обе.
     *
     * @param array<string, mixed> $action
     * @param callable(string): string $name название конверта по его номеру
     */
    public static function action(array $action, callable $name): string
    {
        $envelope = ($action['envelopeId'] ?? null) === null ? '' : '«' . $name((string) $action['envelopeId']) . '»';
        $plan = (int) $action['plan'];
        $actual = (int) $action['actual'];
        $sum = $actual === $plan ? self::rubles($plan) : self::rubles($plan) . ' (на деле ' . self::rubles($actual) . ')';
        $notes = self::notes($action['notes'] ?? null);
        $withNotes = $notes === '' ? '' : ' — купюры: ' . $notes;
        $fresh = self::notes($action['newNotes'] ?? null);
        $purpose = '';
        if (($action['purpose'] ?? null) !== null && $action['purpose'] !== '') {
            $kind = $action['withdrawalKind'] ?? null;
            $purpose = ' — ' . $action['purpose'] . ($kind === null ? '' : ' (' . (self::WITHDRAWAL[$kind] ?? $kind) . ')');
        }

        return match ($action['kind']) {
            'take_from_envelope' => "Достать из конверта $envelope $sum$withNotes",
            'transfer_from_goal' => "Перевести со счёта $envelope на основной счёт $sum",
            'deposit_cash' => "Внести наличные на основной счёт: $sum$withNotes",
            'withdraw_cash' => "Снять в банкомате $sum$withNotes",
            'exchange_notes' => "Разменять $sum" . ($notes === '' ? '' : ": отдать $notes") . ($fresh === '' ? '' : ", получить $fresh"),
            'transfer_to_goal' => "Перевести с основного счёта на счёт $envelope $sum",
            'put_into_envelope' => "Положить в конверт $envelope $sum$withNotes" . ($fresh === '' ? '' : " (из банкомата: $fresh)"),
            'withdrawal_from_cash' => "Вынуть из конверта $envelope $sum$purpose$withNotes",
            'withdrawal_from_bank' => "Вывести со счёта $envelope $sum$purpose",
            'leave_on_main' => "На основном счёте должно остаться $sum",
            default => trim("$envelope $sum"),
        };
    }

    /**
     * Замечание о купюрах.
     *
     * @param array{code: string, envelopeId: ?string, receiptIndex: ?int} $issue
     * @param callable(string): string $name
     */
    public static function noteIssue(array $issue, callable $name): string
    {
        $text = self::NOTE_ISSUES[$issue['code']] ?? 'Проверьте купюры.';
        if (($issue['envelopeId'] ?? null) !== null) {
            return '«' . $name((string) $issue['envelopeId']) . '»: ' . $text;
        }
        if (($issue['receiptIndex'] ?? null) !== null) {
            return 'Поступление ' . ((int) $issue['receiptIndex'] + 1) . ': ' . $text;
        }

        return $text;
    }

    private static function grouped(int $value): string
    {
        return number_format($value, 0, '', self::NBSP);
    }
}

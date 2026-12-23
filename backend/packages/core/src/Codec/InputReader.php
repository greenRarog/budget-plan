<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Codec;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Money\MoneyParseException;
use BudgetPlan\Core\Money\MoneyParser;
use BudgetPlan\Core\Notes\Denomination;
use BudgetPlan\Core\Notes\Notes;
use BudgetPlan\Core\Notes\NotesInput;
use BudgetPlan\Core\Sheet\DocumentInput;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\Receipt;
use BudgetPlan\Core\Sheet\ReceiptKind;
use BudgetPlan\Core\Sheet\Reconciliation;
use BudgetPlan\Core\Sheet\ReconciliationStatus;
use BudgetPlan\Core\Sheet\RowInput;
use BudgetPlan\Core\Sheet\Withdrawal;
use BudgetPlan\Core\Sheet\WithdrawalKind;
use InvalidArgumentException;

/**
 * Разбор формы документа в том виде, в каком её прислал браузер: суммы — строки, как их набрал человек.
 *
 * Здесь проверяется только форма: виды, даты, длины и запись сумм. Правила бюджета
 * (хватает ли денег, всё ли распределено) проверяет расчёт листа.
 */
final class InputReader
{
    public const int MAX_ROWS = 500;
    public const int MAX_RECEIPTS = 20;
    public const int MAX_WITHDRAWALS = 20;
    public const int MAX_TEXT = 120;
    public const int MAX_NOTE = 500;
    public const int MAX_NOTE_COUNT = 999;

    /** @var list<InputError> */
    private array $errors = [];

    /**
     * @param list<Denomination> $defaultAtm купюры банкомата из настроек бюджета
     */
    public static function read(mixed $data, array $defaultAtm): ReadInput
    {
        $reader = new self();
        if (!is_array($data)) {
            return new ReadInput(null, null, [new InputError('', 'invalid')], []);
        }

        $type = DocumentType::tryFrom($reader->string($data, 'type', 'type', 20));
        if ($type === null) {
            $reader->fail('type', 'invalid');
        }
        $date = null;
        $dateText = $reader->string($data, 'date', 'date', 10);
        try {
            $date = Day::of($dateText);
        } catch (InvalidArgumentException) {
            $reader->fail('date', $dateText === '' ? 'required' : 'invalid');
        }
        $note = $reader->string($data, 'note', 'note', self::MAX_NOTE);

        [$receipts, $receiptsOut] = $reader->receipts($data['receipts'] ?? []);
        [$rows, $rowsOut] = $reader->rows($data['rows'] ?? []);
        [$notes, $notesOut] = $reader->notes($data['notes'] ?? [], $defaultAtm);

        $normalized = [
            'type' => $type?->value,
            'date' => $date?->iso,
            'note' => $note,
            'receipts' => $receiptsOut,
            'rows' => $rowsOut,
            'notes' => $notesOut,
        ];
        if ($reader->errors !== [] || $type === null || $date === null) {
            return new ReadInput(null, null, $reader->errors, $normalized);
        }

        return new ReadInput(new DocumentInput($type, $date, $receipts, $rows, $note), $notes, [], $normalized);
    }

    /** @return array{0: list<Receipt>, 1: list<array<string, mixed>>} */
    private function receipts(mixed $data): array
    {
        $items = $this->list($data, 'receipts', self::MAX_RECEIPTS);
        $receipts = [];
        $out = [];
        foreach ($items as $index => $item) {
            $path = "receipts.$index";
            if (!is_array($item)) {
                $this->fail($path, 'invalid');
                continue;
            }
            $source = $this->string($item, 'source', "$path.source", self::MAX_TEXT);
            if ($source === '') {
                $this->fail("$path.source", 'required');
            }
            $amountText = $this->string($item, 'amount', "$path.amount", 40);
            $amount = $this->money($amountText, "$path.amount", required: true);
            $place = $this->enum(Place::class, $item, 'place', "$path.place");
            $kind = $this->enum(ReceiptKind::class, $item, 'kind', "$path.kind");
            // Наличные «уже зачислены» по смыслу: отметка важна только для банка.
            $credited = ($item['alreadyCredited'] ?? true) !== false;
            $out[] = [
                'source' => $source,
                'amount' => $amountText,
                'place' => $place?->value,
                'kind' => $kind?->value,
                'alreadyCredited' => $credited,
            ];
            if ($amount !== null && $place !== null && $kind !== null) {
                $receipts[] = new Receipt($source, $amount, $place, $kind, $credited);
            }
        }

        return [$receipts, $out];
    }

    /** @return array{0: list<RowInput>, 1: list<array<string, mixed>>} */
    private function rows(mixed $data): array
    {
        $items = $this->list($data, 'rows', self::MAX_ROWS);
        $rows = [];
        $out = [];
        foreach ($items as $index => $item) {
            $path = "rows.$index";
            if (!is_array($item)) {
                $this->fail($path, 'invalid');
                continue;
            }
            $envelopeId = $this->string($item, 'envelopeId', "$path.envelopeId", 40);
            if ($envelopeId === '') {
                $this->fail("$path.envelopeId", 'required');
            }
            [$cash, $cashOut] = $this->reconciliation($item['cash'] ?? null, "$path.cash");
            [$bank, $bankOut] = $this->reconciliation($item['bank'] ?? null, "$path.bank");
            $plusText = $this->string($item, 'plus', "$path.plus", 40);
            $plus = $this->money($plusText, "$path.plus", required: false);
            $transferText = $this->string($item, 'transfer', "$path.transfer", 40);
            $transfer = $this->money($transferText, "$path.transfer", required: false);
            $note = $this->string($item, 'note', "$path.note", self::MAX_TEXT);

            $withdrawals = [];
            $withdrawalsOut = [];
            foreach ($this->list($item['withdrawals'] ?? [], "$path.withdrawals", self::MAX_WITHDRAWALS) as $number => $entry) {
                $inner = "$path.withdrawals.$number";
                if (!is_array($entry)) {
                    $this->fail($inner, 'invalid');
                    continue;
                }
                $place = $this->enum(Place::class, $entry, 'place', "$inner.place");
                $kind = $this->enum(WithdrawalKind::class, $entry, 'kind', "$inner.kind");
                $amountText = $this->string($entry, 'amount', "$inner.amount", 40);
                $amount = $this->money($amountText, "$inner.amount", required: true);
                $purpose = $this->string($entry, 'purpose', "$inner.purpose", self::MAX_TEXT);
                $withdrawalsOut[] = [
                    'place' => $place?->value,
                    'kind' => $kind?->value,
                    'amount' => $amountText,
                    'purpose' => $purpose,
                ];
                if ($place !== null && $kind !== null && $amount !== null) {
                    $withdrawals[] = new Withdrawal($place, $amount, $kind, $purpose);
                }
            }

            $out[] = [
                'envelopeId' => $envelopeId,
                'cash' => $cashOut,
                'bank' => $bankOut,
                'plus' => $plusText,
                'transfer' => $transferText,
                'withdrawals' => $withdrawalsOut,
                'note' => $note,
            ];
            if ($cash !== null && $bank !== null && $plus !== null && $transfer !== null) {
                $rows[] = new RowInput($envelopeId, $cash, $bank, $plus, $transfer, $withdrawals, $note);
            }
        }

        return [$rows, $out];
    }

    /** @return array{0: ?Reconciliation, 1: array{status: string, amount: string}} */
    private function reconciliation(mixed $data, string $path): array
    {
        if ($data === null) {
            return [Reconciliation::skipped(), ['status' => ReconciliationStatus::Skipped->value, 'amount' => '']];
        }
        if (!is_array($data)) {
            $this->fail($path, 'invalid');

            return [null, ['status' => ReconciliationStatus::Skipped->value, 'amount' => '']];
        }
        $status = $this->enum(ReconciliationStatus::class, $data, 'status', "$path.status");
        $amountText = $this->string($data, 'amount', "$path.amount", 40);
        $out = ['status' => $status?->value ?? ReconciliationStatus::Skipped->value, 'amount' => ''];
        if ($status === ReconciliationStatus::Entered) {
            $out['amount'] = $amountText;
            $amount = $this->money($amountText, "$path.amount", required: true);

            return [$amount === null ? null : Reconciliation::entered($amount), $out];
        }

        return [
            match ($status) {
                ReconciliationStatus::Confirmed => Reconciliation::confirmed(),
                ReconciliationStatus::Skipped => Reconciliation::skipped(),
                default => null,
            },
            $out,
        ];
    }

    /**
     * @param list<Denomination> $defaultAtm
     * @return array{0: NotesInput, 1: array<string, mixed>}
     */
    private function notes(mixed $data, array $defaultAtm): array
    {
        if (!is_array($data)) {
            $this->fail('notes', 'invalid');
            $data = [];
        }
        $atm = $defaultAtm;
        if (isset($data['atmDenominations'])) {
            $atm = [];
            foreach ($this->list($data['atmDenominations'], 'notes.atmDenominations', count(Denomination::cases())) as $value) {
                $denomination = is_int($value) ? Denomination::tryFrom($value) : null;
                if ($denomination === null || in_array($denomination, $atm, true)) {
                    $this->fail('notes.atmDenominations', 'invalid');
                    continue;
                }
                $atm[] = $denomination;
            }
            if ($atm === []) {
                $this->fail('notes.atmDenominations', 'required');
            }
            usort($atm, static fn (Denomination $a, Denomination $b): int => $b->value <=> $a->value);
        }

        $released = [];
        $releasedOut = [];
        foreach ($this->map($data['released'] ?? [], 'notes.released', self::MAX_ROWS) as $envelopeId => $counts) {
            $notes = $this->noteCounts($counts, "notes.released.$envelopeId");
            if ($notes !== null && !$notes->isEmpty()) {
                $released[(string) $envelopeId] = $notes;
                $releasedOut[(string) $envelopeId] = PlanCodec::notes($notes);
            }
        }
        $receiptNotes = [];
        $receiptsOut = [];
        foreach ($this->map($data['receipts'] ?? [], 'notes.receipts', self::MAX_RECEIPTS) as $index => $counts) {
            if (!is_int($index) && !ctype_digit((string) $index)) {
                $this->fail("notes.receipts.$index", 'invalid');
                continue;
            }
            $notes = $this->noteCounts($counts, "notes.receipts.$index");
            if ($notes !== null && !$notes->isEmpty()) {
                $receiptNotes[(int) $index] = $notes;
                $receiptsOut[(string) $index] = PlanCodec::notes($notes);
            }
        }

        return [
            new NotesInput($atm, $released, $receiptNotes),
            [
                'atmDenominations' => array_map(static fn (Denomination $d): int => $d->value, $atm),
                'released' => $releasedOut,
                'receipts' => $receiptsOut,
            ],
        ];
    }

    private function noteCounts(mixed $data, string $path): ?Notes
    {
        if (!is_array($data)) {
            $this->fail($path, 'invalid');

            return null;
        }
        $counts = [];
        foreach ($data as $value => $count) {
            $denomination = Denomination::tryFrom((int) $value);
            if ($denomination === null || (string) $denomination->value !== (string) $value
                || !is_int($count) || $count < 0 || $count > self::MAX_NOTE_COUNT) {
                $this->fail($path, 'invalid');

                return null;
            }
            $counts[$denomination->value] = $count;
        }

        return Notes::of($counts);
    }

    private function money(string $text, string $path, bool $required): ?Money
    {
        if ($text === '' && !$required) {
            return Money::zero();
        }
        try {
            return MoneyParser::parse($text);
        } catch (MoneyParseException $exception) {
            $this->fail($path, $exception->error->value);

            return null;
        }
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @param array<array-key, mixed> $data
     * @return ?T
     */
    private function enum(string $enum, array $data, string $key, string $path): ?\BackedEnum
    {
        $value = $data[$key] ?? null;
        $case = is_string($value) ? $enum::tryFrom($value) : null;
        if ($case === null) {
            $this->fail($path, $value === null || $value === '' ? 'required' : 'invalid');
        }

        return $case;
    }

    /** @param array<array-key, mixed> $data */
    private function string(array $data, string $key, string $path, int $max): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value)) {
            $this->fail($path, 'invalid');

            return '';
        }
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            $this->fail($path, 'too_long');

            return '';
        }

        return $value;
    }

    /** @return list<mixed> */
    private function list(mixed $data, string $path, int $max): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            $this->fail($path, 'invalid');

            return [];
        }
        if (count($data) > $max) {
            $this->fail($path, 'too_many');

            return [];
        }

        return $data;
    }

    /** @return array<array-key, mixed> */
    private function map(mixed $data, string $path, int $max): array
    {
        if (!is_array($data)) {
            $this->fail($path, 'invalid');

            return [];
        }
        if (count($data) > $max) {
            $this->fail($path, 'too_many');

            return [];
        }

        return $data;
    }

    private function fail(string $path, string $code): void
    {
        $this->errors[] = new InputError($path, $code);
    }
}

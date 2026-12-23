<?php

namespace App\Ledger;

use App\Models\User;
use App\Vault\BudgetVault;
use App\Vault\IntegrityViolation;
use App\Vault\OpenBudget;
use App\Vault\StateConflict;
use BudgetPlan\Core\Actions\ActionPlanner;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Codec\DocumentCodec;
use BudgetPlan\Core\Codec\InputReader;
use BudgetPlan\Core\Codec\LedgerCodec;
use BudgetPlan\Core\Codec\PlanCodec;
use BudgetPlan\Core\Sheet\ComputedDocument;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\SheetCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Документы бюджета: предпросмотр, фиксация, изменение и удаление последнего, история.
 *
 * Чей бюджет — определяет только владелец из сессии. Каждое изменение выполняется одной операцией:
 * документ и новые остатки записываются вместе или не записываются вовсе.
 */
final class DocumentService
{
    public const string KIND = 'document';

    public function __construct(private readonly BudgetVault $vault)
    {
    }

    /**
     * Расчёт без записи. С номером последнего документа — расчёт его новой версии.
     *
     * @return array<string, mixed>
     */
    public function preview(User $user, mixed $form, ?int $replaces): array
    {
        $open = $this->vault->open($user);
        $data = BudgetData::fromArray($open->state);
        if ($replaces !== null) {
            $this->rewind($open, $data, $this->row($open, $replaces), $replaces);
        }

        return $this->evaluate($data, $form)->toArray();
    }

    /** @return array{number: int, stateVersion: int, repeated: bool} */
    public function commit(User $user, mixed $form, int $stateVersion, string $requestKey): array
    {
        return $this->vault->transaction($user, function (OpenBudget $open) use ($form, $stateVersion, $requestKey): array {
            // Повтор запроса после потери связи: документ уже есть, второй не создаётся.
            $existing = DB::table('documents')
                ->where('budget_id', $open->budgetId)
                ->where('request_key', $requestKey)
                ->first();
            if ($existing !== null) {
                return ['number' => (int) $existing->number, 'stateVersion' => $open->stateVersion, 'repeated' => true];
            }
            if ($open->stateVersion !== $stateVersion) {
                throw new StateConflict();
            }

            $data = BudgetData::fromArray($open->state);
            $evaluation = $this->accepted($this->evaluate($data, $form));
            $number = $data->documentCount() + 1;
            $sequence = $data->nextSequence++;

            DB::table('documents')->insert([
                'id' => (string) Str::uuid(),
                'budget_id' => $open->budgetId,
                'number' => $number,
                'request_key' => $requestKey,
                'record' => $this->vault->seal($open, self::KIND, $sequence, $this->record($data, $evaluation, $number)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $data->documentSequences[] = $sequence;
            $this->apply($data, $evaluation);
            DB::table('drafts')->where('budget_id', $open->budgetId)->delete();
            $saved = $this->vault->save($open, $data->toArray());

            return ['number' => $number, 'stateVersion' => $saved->stateVersion, 'repeated' => false];
        });
    }

    /**
     * Изменение последнего документа. Хранится только новая версия (R09).
     *
     * @return array{number: int, stateVersion: int, repeated: bool}
     */
    public function replace(User $user, int $number, mixed $form, int $stateVersion, string $requestKey): array
    {
        return $this->vault->transaction($user, function (OpenBudget $open) use ($number, $form, $stateVersion, $requestKey): array {
            $row = $this->row($open, $number);
            if ($row->request_key === $requestKey) {
                return ['number' => $number, 'stateVersion' => $open->stateVersion, 'repeated' => true];
            }
            $data = BudgetData::fromArray($open->state);
            $this->rewind($open, $data, $row, $number);
            if ($open->stateVersion !== $stateVersion) {
                throw new StateConflict();
            }

            $evaluation = $this->accepted($this->evaluate($data, $form));
            $sequence = $data->nextSequence++;
            DB::table('documents')->where('id', $row->id)->update([
                'request_key' => $requestKey,
                'record' => $this->vault->seal($open, self::KIND, $sequence, $this->record($data, $evaluation, $number)),
                'updated_at' => now(),
            ]);
            $data->documentSequences[$number - 1] = $sequence;
            $this->apply($data, $evaluation);
            DB::table('drafts')->where('budget_id', $open->budgetId)->delete();
            $saved = $this->vault->save($open, $data->toArray());

            return ['number' => $number, 'stateVersion' => $saved->stateVersion, 'repeated' => false];
        });
    }

    /**
     * Удаление последнего документа: остатки возвращаются к состоянию до него.
     *
     * @return array{number: int, stateVersion: int, repeated: bool}
     */
    public function delete(User $user, int $number, int $stateVersion, string $requestKey): array
    {
        return $this->vault->transaction($user, function (OpenBudget $open) use ($number, $stateVersion, $requestKey): array {
            $data = BudgetData::fromArray($open->state);
            if (($data->lastDeletion['key'] ?? null) === $requestKey) {
                return ['number' => $number, 'stateVersion' => $open->stateVersion, 'repeated' => true];
            }
            $row = $this->row($open, $number);
            $this->rewind($open, $data, $row, $number);
            if ($open->stateVersion !== $stateVersion) {
                throw new StateConflict();
            }

            DB::table('documents')->where('id', $row->id)->delete();
            array_pop($data->documentSequences);
            $data->lastDeletion = ['key' => $requestKey, 'number' => $number];
            $saved = $this->vault->save($open, $data->toArray());

            return ['number' => $number, 'stateVersion' => $saved->stateVersion, 'repeated' => false];
        });
    }

    /**
     * История: по строке на документ, от первого к последнему.
     *
     * @return list<array<string, mixed>>
     */
    public function history(User $user): array
    {
        $open = $this->vault->open($user);
        $data = BudgetData::fromArray($open->state);
        $list = [];
        foreach ($this->records($open, $data) as $number => $stored) {
            $totals = $stored['document']['totals'];
            $list[] = [
                'number' => $number,
                'date' => $stored['document']['date'],
                'type' => $stored['document']['type'],
                'committedAt' => $stored['committedAt'],
                'receipts' => $totals['receipts'],
                'income' => $totals['income'],
                'withdrawn' => $totals['withdrawnStorageActual'] + $totals['withdrawnTargetActual'],
                'isLast' => $number === $data->documentCount(),
            ];
        }

        return $list;
    }

    /**
     * Документ из истории: с названиями и суммами на момент фиксации.
     *
     * @return array<string, mixed>
     */
    public function show(User $user, int $number): array
    {
        return $this->read($user, $number)[0];
    }

    /**
     * Документ из истории вместе с настройками бюджета: для печати нужен часовой пояс владельца.
     *
     * @return array{array<string, mixed>, array{timezone: string, atmDenominations: list<int>}}
     */
    public function read(User $user, int $number): array
    {
        $open = $this->vault->open($user);
        $data = BudgetData::fromArray($open->state);
        $stored = $this->unseal($open, $data, $this->row($open, $number), $number);

        return [[
            'number' => $number,
            'isLast' => $number === $data->documentCount(),
            'committedAt' => $stored['committedAt'],
            'tree' => $stored['tree'],
            'mainEnvelopeId' => $stored['mainEnvelopeId'],
            'form' => $stored['form'],
            'document' => $stored['document'],
            'plan' => $stored['plan'],
        ], $data->settings];
    }

    /**
     * Всё, что нужно отчётам: состояние бюджета и рассчитанные документы по порядку номеров.
     *
     * @return array{BudgetData, list<ComputedDocument>}
     */
    public function archive(User $user): array
    {
        $open = $this->vault->open($user);
        $data = BudgetData::fromArray($open->state);

        return [$data, array_values(array_map(
            static fn (array $stored): ComputedDocument => DocumentCodec::decode($stored['document']),
            $this->records($open, $data),
        ))];
    }

    private function evaluate(BudgetData $data, mixed $form): Evaluation
    {
        $read = InputReader::read($form, $data->atmDenominations());
        if (!$read->isValid()) {
            return new Evaluation($read, null, null);
        }
        $today = Day::of(CarbonImmutable::now($data->settings['timezone'])->format('Y-m-d'));
        $result = SheetCalculator::calculate($data->budgetState(), $read->document, $today);
        // Список действий и купюры строятся только для документа без нарушений.
        $plan = $result->isValid() ? ActionPlanner::plan($result->document, $read->notes) : null;

        return new Evaluation($read, $result, $plan);
    }

    private function accepted(Evaluation $evaluation): Evaluation
    {
        if (!$evaluation->isValid()) {
            throw new DocumentRejected($evaluation->formErrors(), $evaluation->violations());
        }

        return $evaluation;
    }

    /**
     * Запись документа: форма, состояние до него, названия на момент фиксации, результат расчёта и действия.
     *
     * @return array<string, mixed>
     */
    private function record(BudgetData $data, Evaluation $evaluation, int $number): array
    {
        return [
            'schema' => 1,
            'number' => $number,
            'committedAt' => now()->toIso8601String(),
            'form' => $evaluation->read->normalized,
            'before' => $data->ledger,
            'usedBefore' => array_map(strval(...), array_keys($data->used)),
            'tree' => BudgetData::encodeTree($data->tree),
            'mainEnvelopeId' => $data->mainEnvelopeId,
            'document' => DocumentCodec::encode($evaluation->result->document),
            'plan' => PlanCodec::encode($evaluation->plan),
        ];
    }

    /** Переносит результат документа в остатки и запоминает привычные суммы и названия. */
    private function apply(BudgetData $data, Evaluation $evaluation): void
    {
        $input = $evaluation->read->document;
        $ledger = $data->ledger;
        $ledger['balances'] = LedgerCodec::encodeBalances($evaluation->result->stateAfter);
        $ledger['lastDocumentDate'] = $input->date->iso;

        $purposes = [];
        foreach ($input->rows as $row) {
            $data->used[$row->envelopeId] = true;
            $distributes = $input->type === DocumentType::Full || $input->type === DocumentType::Quick;
            if ($distributes && (!$row->plus->isZero() || !$row->transfer->isZero())) {
                $ledger['habits'][$row->envelopeId] = ['plus' => $row->plus->kopecks, 'transfer' => $row->transfer->kopecks];
            }
            foreach ($row->withdrawals as $withdrawal) {
                $purposes[] = $withdrawal->purpose;
            }
        }
        $sources = array_map(static fn ($receipt): string => $receipt->source, $input->receipts);
        $ledger['sources'] = BudgetData::remember($ledger['sources'], $sources);
        $ledger['purposes'] = BudgetData::remember($ledger['purposes'], $purposes);
        $data->ledger = $ledger;
    }

    /**
     * Возвращает остатки к состоянию до последнего документа. Для любого другого документа — отказ.
     */
    private function rewind(OpenBudget $open, BudgetData $data, object $row, int $number): void
    {
        if ($number !== $data->documentCount()) {
            throw new DocumentImmutable();
        }
        $stored = $this->unseal($open, $data, $row, $number);
        $data->ledger = $stored['before'];
        // Конверт, который встречался только в этом документе, снова считается неиспользованным.
        $data->used = array_fill_keys($stored['usedBefore'], true);
        $data->reviveEnvelopesWithMoney();
    }

    private function row(OpenBudget $open, int $number): object
    {
        $row = DB::table('documents')->where('budget_id', $open->budgetId)->where('number', $number)->first();
        if ($row === null) {
            throw new ModelNotFoundException();
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function unseal(OpenBudget $open, BudgetData $data, object $row, int $number): array
    {
        $sequence = $data->documentSequences[$number - 1] ?? null;
        if ($sequence === null) {
            throw new IntegrityViolation();
        }

        return $this->vault->unseal($open, self::KIND, $sequence, $row->record);
    }

    /** @return array<int, array<string, mixed>> номер => запись */
    private function records(OpenBudget $open, BudgetData $data): array
    {
        $rows = DB::table('documents')->where('budget_id', $open->budgetId)->orderBy('number')->get();
        // Число строк обязано совпасть с учётом внутри зашифрованного состояния: пропажа документа заметна.
        if ($rows->count() !== $data->documentCount()) {
            throw new IntegrityViolation();
        }
        $records = [];
        foreach ($rows as $row) {
            $records[(int) $row->number] = $this->unseal($open, $data, $row, (int) $row->number);
        }

        return $records;
    }
}

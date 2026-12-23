<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests;

use BudgetPlan\Core\Actions\ActionPlanner;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Codec\DocumentCodec;
use BudgetPlan\Core\Codec\InputError;
use BudgetPlan\Core\Codec\InputReader;
use BudgetPlan\Core\Codec\LedgerCodec;
use BudgetPlan\Core\Codec\PlanCodec;
use BudgetPlan\Core\Notes\Denomination;
use BudgetPlan\Core\Notes\NotesInput;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\ReconciliationStatus;
use BudgetPlan\Core\Sheet\SheetCalculator;
use BudgetPlan\Core\Sheet\ViolationCode;
use BudgetPlan\Core\Sheet\WithdrawalKind;
use BudgetPlan\Core\Tests\Support\Fixture;
use BudgetPlan\Core\Tests\Support\RandomSheets;
use BudgetPlan\Core\Tree\EnvelopeTree;
use BudgetPlan\Core\Tree\NodeKind;
use BudgetPlan\Core\Tree\TreeNode;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Запись документов для хранения и разбор формы из браузера. Все значения вымышлены. */
final class CodecTest extends TestCase
{
    public function testStoredDocumentReadsBackExactly(): void
    {
        $random = new Randomizer(new Mt19937(20261223));
        $checked = 0;
        for ($i = 0; $i < 1500; $i++) {
            $state = RandomSheets::state($random);
            $result = SheetCalculator::calculate($state, RandomSheets::input($random, $state), Day::of('2026-12-22'));
            $document = $result->document;

            $stored = DocumentCodec::encode($document);
            // Запись проходит через JSON, как в хранилище.
            $read = DocumentCodec::decode(json_decode(json_encode($stored, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));

            self::assertEquals($document, $read);
            self::assertSame($stored, DocumentCodec::encode($read));
            $checked += $result->isValid() ? 1 : 0;
        }
        // Проверка должна охватить и зафиксированные, и отклонённые листы.
        self::assertGreaterThan(300, $checked);
        self::assertLessThan(1500, $checked);
    }

    public function testStoredDocumentCarriesSheetColumnsForDisplay(): void
    {
        // C17: остаток наличными 2 500, в банке 3 000, плюс 4 000, перенос 3 000.
        $state = Fixture::state([Fixture::env('main'), Fixture::env('a', cash: 2500, bank: 3000)]);
        $result = Fixture::calc($state, DocumentType::Full, [Fixture::bankIncome(4000, false)], [
            Fixture::row('a', plus: 4000, transfer: 3000),
            Fixture::row('main'),
        ]);
        self::assertTrue($result->isValid());

        $stored = DocumentCodec::encode($result->document);
        $row = $stored['rows'][array_search('a', array_column($stored['rows'], 'envelopeId'), true)];

        self::assertSame(650_000, $row['sum']);
        self::assertSame(350_000, $row['cash']['endPlan']);
        self::assertSame(600_000, $row['bank']['endPlan']);
        self::assertSame(0, $stored['totals']['remaining']);
        self::assertSame('full', $stored['type']);
        self::assertSame(Fixture::TODAY, $stored['date']);
    }

    public function testBalancesAreStoredWithoutEmptyEnvelopesAndReadInTreeOrder(): void
    {
        [$tree] = EnvelopeTree::build([
            new TreeNode('g', NodeKind::Group, 'Группа'),
            new TreeNode('b', NodeKind::Envelope, 'Б', 'g', EnvelopeType::Savings),
            new TreeNode('a', NodeKind::Envelope, 'А', null, EnvelopeType::Current),
            new TreeNode('old', NodeKind::Envelope, 'Старый', null, EnvelopeType::Current, archived: true),
            new TreeNode('new', NodeKind::Envelope, 'Новый', null, EnvelopeType::Reserve),
        ]);
        self::assertNotNull($tree);
        $state = Fixture::state([
            Fixture::env('a', cash: 1500, bank: 20000, bankExact: 19800),
            Fixture::env('b', type: EnvelopeType::Savings, bank: 100000),
            Fixture::env('new', type: EnvelopeType::Reserve, reconciledOn: null),
        ], 'a');

        $stored = LedgerCodec::encodeBalances($state);
        $read = LedgerCodec::state($tree, json_decode(json_encode($stored), true), 'a', '2026-11-20');

        // Пустой конверт, которого не касались, в записи не хранится.
        self::assertSame(['a', 'b'], array_keys($stored));
        // Читается в порядке дерева, а не в порядке записи.
        self::assertSame(['b', 'a', 'new'], array_keys($read->envelopes));
        self::assertSame(1_980_000, $read->envelope('a')->bank->exact->kopecks);
        self::assertSame(2_000_000, $read->envelope('a')->bank->plan->kopecks);
        self::assertSame(EnvelopeType::Savings, $read->envelope('b')->type);
        self::assertSame(10_000_000, $read->envelope('b')->bank->plan->kopecks);
        self::assertTrue($read->envelope('new')->canBeArchived());
        self::assertNull($read->envelope('old'));
        self::assertSame('a', $read->mainEnvelopeId);
        self::assertSame('2026-11-20', $read->lastDocumentDate->iso);
    }

    public function testActionPlanIsWrittenForDisplay(): void
    {
        // C20: снять только нужное.
        $state = Fixture::state([Fixture::env('main'), Fixture::env('b'), Fixture::env('c')]);
        $result = Fixture::calc($state, DocumentType::Full, [Fixture::bankIncome(60000, false)], [
            Fixture::row('main', plus: 20000, transfer: 20000),
            Fixture::row('b', plus: 10000),
            Fixture::row('c', plus: 30000, transfer: 25000),
        ]);
        self::assertTrue($result->isValid());

        $plan = PlanCodec::encode(ActionPlanner::plan($result->document, NotesInput::defaults()));
        $kinds = array_column($plan['actions'], 'kind');

        self::assertTrue($plan['matchesSheet']);
        self::assertSame(1_500_000, $plan['notes']['atmWithdrawAmount']);
        self::assertSame(['5000' => 3], $plan['notes']['atmWithdraw']);
        self::assertContains('withdraw_cash', $kinds);
        self::assertContains('transfer_to_goal', $kinds);
        self::assertNotContains('deposit_cash', $kinds);
        self::assertSame(['5000' => 2], $plan['notes']['rows'][array_search('b', array_column($plan['notes']['rows'], 'envelopeId'), true)]['putInNew']);
        json_encode($plan, JSON_THROW_ON_ERROR);
    }

    public function testViolationIsWrittenWithoutFreeText(): void
    {
        $state = Fixture::state([Fixture::env('main'), Fixture::env('a')]);
        $result = Fixture::calc($state, DocumentType::Full, [Fixture::bankIncome(1000, false)], [Fixture::row('a', plus: 500)]);

        $violation = $result->find(ViolationCode::NotFullyDistributed);
        self::assertNotNull($violation);

        self::assertSame(
            ['code' => 'not_fully_distributed', 'envelopeId' => null, 'place' => null, 'amount' => 50_000, 'detail' => null],
            PlanCodec::violation($violation),
        );
    }

    /** @return array<string, mixed> */
    private static function form(): array
    {
        return [
            'type' => 'full',
            'date' => '2026-12-22',
            'note' => ' Аванс ',
            'receipts' => [
                ['source' => ' Работа ', 'amount' => '50 000', 'place' => 'bank', 'kind' => 'income', 'alreadyCredited' => true],
                ['source' => 'Сейф', 'amount' => '5000,00', 'place' => 'cash', 'kind' => 'storage_return'],
            ],
            'rows' => [
                [
                    'envelopeId' => 'main',
                    'cash' => ['status' => 'confirmed'],
                    'bank' => ['status' => 'entered', 'amount' => '53 800,50'],
                    'plus' => '16000',
                    'transfer' => '16 000',
                ],
                [
                    'envelopeId' => 'a',
                    'cash' => ['status' => 'skipped', 'amount' => '123'],
                    'plus' => '−1 000',
                    'transfer' => '',
                    'withdrawals' => [
                        ['place' => 'cash', 'kind' => 'storage', 'amount' => '2 000', 'purpose' => ' В сейф '],
                    ],
                    'note' => 'пометка',
                ],
            ],
            'notes' => [
                'atmDenominations' => [1000, 5000],
                'released' => ['a' => ['5000' => 1, '500' => 0]],
                'receipts' => ['1' => ['5000' => 1]],
            ],
        ];
    }

    public function testFormIsReadAsTheOwnerTypedIt(): void
    {
        $read = InputReader::read(self::form(), Denomination::descending());

        self::assertSame([], $read->errors);
        self::assertTrue($read->isValid());
        $document = $read->document;
        self::assertSame(DocumentType::Full, $document->type);
        self::assertSame('2026-12-22', $document->date->iso);
        self::assertSame('Аванс', $document->note);

        self::assertSame('Работа', $document->receipts[0]->source);
        self::assertSame(5_000_000, $document->receipts[0]->amount->kopecks);
        self::assertSame(Place::Bank, $document->receipts[0]->place);
        self::assertTrue($document->receipts[0]->alreadyCredited);
        self::assertSame(500_000, $document->receipts[1]->amount->kopecks);

        [$main, $a] = $document->rows;
        self::assertSame(ReconciliationStatus::Confirmed, $main->cash->status);
        self::assertSame(ReconciliationStatus::Entered, $main->bank->status);
        self::assertSame(5_380_050, $main->bank->entered->kopecks);
        self::assertSame(1_600_000, $main->plus->kopecks);
        self::assertSame(1_600_000, $main->transfer->kopecks);
        // Пропущенная сверка суммы не несёт, отсутствующее место считается несверенным.
        self::assertSame(ReconciliationStatus::Skipped, $a->cash->status);
        self::assertNull($a->cash->entered);
        self::assertSame(ReconciliationStatus::Skipped, $a->bank->status);
        self::assertSame(-100_000, $a->plus->kopecks);
        self::assertSame(0, $a->transfer->kopecks);
        self::assertSame(WithdrawalKind::Storage, $a->withdrawals[0]->kind);
        self::assertSame(200_000, $a->withdrawals[0]->amount->kopecks);
        self::assertSame('В сейф', $a->withdrawals[0]->purpose);
        self::assertSame('пометка', $a->note);

        self::assertSame([Denomination::R5000, Denomination::R1000], $read->notes->atmDenominations);
        self::assertSame(['5000' => 1], PlanCodec::notes($read->notes->released['a']));
        self::assertSame(['5000' => 1], PlanCodec::notes($read->notes->receiptNotes[1]));

        // Очищенная форма хранит суммы так, как их набрали, и читается заново в тот же документ.
        self::assertSame('50 000', $read->normalized['receipts'][0]['amount']);
        self::assertSame('−1 000', $read->normalized['rows'][1]['plus']);
        self::assertSame('', $read->normalized['rows'][1]['cash']['amount']);
        $again = InputReader::read($read->normalized, Denomination::descending());
        self::assertEquals($document, $again->document);
        self::assertEquals($read->notes, $again->notes);
        self::assertSame($read->normalized, $again->normalized);
    }

    public function testEveryDenominationCanBeNamedInTheForm(): void
    {
        // Банкомат выдаёт все шесть номиналов, из конверта вынимают и мелкие купюры.
        $form = self::form();
        $form['notes']['atmDenominations'] = [100, 200, 500, 1000, 2000, 5000];
        $form['notes']['released']['a'] = ['500' => 1, '200' => 2, '100' => 1];

        $read = InputReader::read($form, [Denomination::R5000]);

        self::assertSame([], $read->errors);
        self::assertSame(Denomination::descending(), $read->notes->atmDenominations);
        self::assertSame(['500' => 1, '200' => 2, '100' => 1], PlanCodec::notes($read->notes->released['a']));
        self::assertSame([5000, 2000, 1000, 500, 200, 100], $read->normalized['notes']['atmDenominations']);

        // Список в форме не назван: берётся список из настроек бюджета.
        unset($form['notes']['atmDenominations']);
        $default = InputReader::read($form, [Denomination::R1000, Denomination::R200, Denomination::R100]);
        self::assertSame([Denomination::R1000, Denomination::R200, Denomination::R100], $default->notes->atmDenominations);

        // Повтор, лишнее значение и купюра 50 ₽ отклоняются.
        foreach ([[100, 100], [5000, 2000, 1000, 500, 200, 100, 100], [200, 50]] as $rejected) {
            $form['notes']['atmDenominations'] = $rejected;
            $codes = array_map(static fn (InputError $e): string => $e->path . ':' . $e->code, InputReader::read($form, [])->errors);
            self::assertContains('notes.atmDenominations', array_map(static fn (string $c): string => explode(':', $c)[0], $codes));
        }
    }

    public function testDefaultsWhenOptionalPartsAreAbsent(): void
    {
        $read = InputReader::read(['type' => 'revision', 'date' => '2026-12-22'], [Denomination::R1000]);

        self::assertTrue($read->isValid());
        self::assertSame([], $read->document->rows);
        self::assertSame([], $read->document->receipts);
        self::assertSame([Denomination::R1000], $read->notes->atmDenominations);
        self::assertSame([1000], $read->normalized['notes']['atmDenominations']);
    }

    public function testFormErrorsPointAtTheField(): void
    {
        $form = self::form();
        $form['type'] = 'monthly';
        $form['date'] = '2026-02-30';
        $form['receipts'][0]['amount'] = '12,345';
        $form['receipts'][0]['source'] = '';
        $form['receipts'][1]['place'] = 'pocket';
        $form['receipts'][1]['amount'] = '';
        $form['rows'][0]['bank'] = ['status' => 'entered', 'amount' => ''];
        $form['rows'][0]['plus'] = '1e5';
        $form['rows'][1]['transfer'] = '99999999999';
        $form['rows'][1]['withdrawals'][0]['kind'] = null;
        $form['rows'][1]['note'] = str_repeat('я', 121);
        $form['notes']['atmDenominations'] = [50];
        $form['notes']['released']['a'] = ['5000' => -1];

        $read = InputReader::read($form, Denomination::descending());

        self::assertFalse($read->isValid());
        self::assertNull($read->document);
        self::assertEqualsCanonicalizing([
            'type:invalid',
            'date:invalid',
            'receipts.0.source:required',
            'receipts.0.amount:too_many_decimals',
            'receipts.1.amount:empty',
            'receipts.1.place:invalid',
            'rows.0.bank.amount:empty',
            'rows.0.plus:format',
            'rows.1.transfer:too_large',
            'rows.1.withdrawals.0.kind:required',
            'rows.1.note:too_long',
            'notes.atmDenominations:invalid',
            'notes.atmDenominations:required',
            'notes.released.a:invalid',
        ], array_map(static fn (InputError $e): string => $e->path . ':' . $e->code, $read->errors));
    }

    public function testMalformedFormIsRejectedWithoutExceptions(): void
    {
        $cases = [
            null,
            'text',
            [],
            ['type' => ['full'], 'date' => 20261222],
            ['type' => 'full', 'date' => '2026-12-22', 'receipts' => 'none', 'rows' => ['x'], 'notes' => 5],
            ['type' => 'full', 'date' => '2026-12-22', 'rows' => ['a' => []]],
            ['type' => 'full', 'date' => '2026-12-22', 'rows' => array_fill(0, 501, [])],
            ['type' => 'full', 'date' => '2026-12-22', 'receipts' => array_fill(0, 21, [])],
            ['type' => 'full', 'date' => '2026-12-22', 'rows' => [['envelopeId' => 'a', 'cash' => 'yes', 'withdrawals' => [1]]]],
            ['type' => 'full', 'date' => '2026-12-22', 'notes' => ['receipts' => ['first' => ['5000' => 1]], 'released' => ['a' => 3]]],
            ['type' => 'full', 'date' => '2026-12-22', 'notes' => ['released' => ['a' => ['5000' => '2']]]],
            ['type' => 'full', 'date' => '2026-12-22', 'notes' => ['released' => ['a' => ['700' => 1]]]],
            ['type' => 'full', 'date' => '2026-12-22', 'notes' => ['atmDenominations' => [5000, 5000]]],
        ];
        foreach ($cases as $index => $case) {
            $read = InputReader::read($case, Denomination::descending());
            self::assertFalse($read->isValid(), 'случай ' . $index);
            self::assertNotSame([], $read->errors, 'случай ' . $index);
        }
    }

    public function testRulesOfTheBudgetAreLeftToTheCalculator(): void
    {
        // Минус в остатке и нулевое поступление — не ошибки записи: их отклоняет расчёт листа (C19).
        $read = InputReader::read([
            'type' => 'full',
            'date' => '2026-12-22',
            'receipts' => [['source' => 'Работа', 'amount' => '0', 'place' => 'bank', 'kind' => 'income']],
            'rows' => [['envelopeId' => 'a', 'cash' => ['status' => 'entered', 'amount' => '-4000']]],
        ], Denomination::descending());
        self::assertTrue($read->isValid());

        $result = SheetCalculator::calculate(
            Fixture::state([Fixture::env('main'), Fixture::env('a')]),
            $read->document,
            Day::of('2026-12-22'),
        );

        self::assertTrue($result->has(ViolationCode::NegativeBalanceEntered));
        self::assertTrue($result->has(ViolationCode::ReceiptNotPositive));
        self::assertNull($result->stateAfter);
    }
}

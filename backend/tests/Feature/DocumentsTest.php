<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Конверты и документы через сервер: дерево (R03), фиксация одной операцией, повтор запроса,
 * вторая вкладка, изменение последнего документа и неизменяемость остальных (R09, C14).
 * Все названия и суммы вымышлены.
 */
final class DocumentsTest extends TestCase
{
    use BuildsBudget;

    /** Владелец с конвертами «основной, цель, два наличных» и пустой начальной ревизией. */
    private function ownerWithEnvelopes(string $email = 'owner@example.test'): User
    {
        $user = $this->verified($email);
        $this->login($email)->assertOk();
        $this->today = $this->budget()['today'];
        $this->putJson('/api/budget/tree', [
            'stateVersion' => 1,
            'mainEnvelopeId' => 'main',
            'nodes' => [
                self::envelope('main', 'Продукты'),
                self::envelope('goal', 'Отпуск', 'future'),
                self::envelope('a', 'Дом'),
                self::envelope('b', 'Резерв', 'reserve'),
            ],
        ])->assertOk();
        $this->commit($this->form('initial', [], [self::row('main'), self::row('goal'), self::row('a'), self::row('b')]))
            ->assertStatus(201)->assertJsonPath('number', 1);

        return $user;
    }

    /** @return array<string, mixed> C1: 30 000 в банк и 5 000 наличными */
    private function c1(string $lastPlus = '4000'): array
    {
        return $this->form('full', [self::income('30 000'), self::income('5 000', 'cash', source: 'Подработка')], [
            self::row('main', '20000', '20000', bank: '30000'),
            self::row('goal', '5000', '5000'),
            self::row('a', '6000'),
            self::row('b', $lastPlus),
        ]);
    }

    public function testTreeWithThreeLevelsKeepsOrderAndTotalsAreNotDoubled(): void
    {
        $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $today = $this->budget()['today'];
        $nodes = [
            self::envelope('food', 'Продукты'),
            self::group('home', 'Дом'),
            self::group('repair', 'Ремонт', 'home'),
            self::envelope('tools', 'Инструменты', 'future', 'repair'),
            self::envelope('paint', 'Краска', 'future', 'repair'),
            self::envelope('rent', 'Аренда', 'current', 'home'),
        ];

        $saved = $this->putJson('/api/budget/tree', ['stateVersion' => 1, 'mainEnvelopeId' => 'food', 'nodes' => $nodes])
            ->assertOk()->json();
        self::assertSame(['food', 'home', 'repair', 'tools', 'paint', 'rent'], array_column($saved['tree'], 'id'));
        self::assertSame([0, 0, 1, 2, 2, 1], array_column($saved['tree'], 'depth'));
        self::assertSame(2, $saved['stateVersion']);

        // Начальная ревизия вносит остатки.
        $this->postJson('/api/budget/documents', [
            'stateVersion' => 2,
            'requestKey' => (string) Str::uuid(),
            'form' => ['type' => 'initial', 'date' => $today, 'rows' => [
                self::row('food', cash: '3000', bank: '19960'),
                self::row('tools', cash: '1000', bank: '460'),
                self::row('paint', cash: '2500'),
                self::row('rent', bank: '15000'),
            ]],
        ])->assertStatus(201);

        $budget = $this->budget();
        $totals = array_column($budget['tree'], 'totals', 'id');
        self::assertSame(350_000, $totals['repair']['cashPlan']);
        self::assertSame(50_000, $totals['repair']['bankPlan']);
        self::assertSame(46_000, $totals['repair']['bankExact']);
        self::assertSame(1_550_000, $totals['home']['bankPlan']);
        // Итог бюджета — сумма конвертов. Группы второй раз не считаются.
        self::assertSame(650_000, $budget['total']['cashPlan']);
        self::assertSame(3_550_000, $budget['total']['bankPlan']);
        self::assertSame(3_542_000, $budget['total']['bankExact']);
        self::assertSame(
            $budget['total']['cashPlan'] + $budget['total']['bankPlan'],
            $totals['food']['cashPlan'] + $totals['food']['bankPlan'] + $totals['home']['cashPlan'] + $totals['home']['bankPlan'],
        );

        // Цикл, чужой родитель и конверт с деньгами в архиве отклоняются, дерево остаётся прежним.
        $version = $budget['stateVersion'];
        $cycle = $nodes;
        $cycle[1]['parentId'] = 'repair';
        $this->putJson('/api/budget/tree', ['stateVersion' => $version, 'mainEnvelopeId' => 'food', 'nodes' => $cycle])
            ->assertStatus(422)->assertJsonPath('code', 'tree_rejected')->assertJsonFragment(['code' => 'cycle']);
        $archived = $nodes;
        $archived[3]['archived'] = true;
        $this->putJson('/api/budget/tree', ['stateVersion' => $version, 'mainEnvelopeId' => 'food', 'nodes' => $archived])
            ->assertStatus(422)->assertJsonPath('errors.0', ['code' => 'archived_with_balance', 'nodeId' => 'tools']);
        $retyped = $nodes;
        $retyped[4]['type'] = 'savings';
        $this->putJson('/api/budget/tree', ['stateVersion' => $version, 'mainEnvelopeId' => 'food', 'nodes' => $retyped])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'type_changed');
        $this->putJson('/api/budget/tree', ['stateVersion' => $version, 'mainEnvelopeId' => 'rent', 'nodes' => $nodes])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'main_changed');
        $this->putJson('/api/budget/tree', ['stateVersion' => $version, 'mainEnvelopeId' => 'food', 'nodes' => array_slice($nodes, 0, 4)])
            ->assertStatus(422)->assertJsonFragment(['code' => 'used_envelope_removed']);
        self::assertSame($version, $this->version());

        // Переименование и перенос разрешены. Новый пустой конверт можно сразу убрать в архив.
        $moved = $nodes;
        $moved[5] = self::envelope('rent', 'Квартира', 'current');
        $moved[] = self::envelope('spare', 'Запасной', 'savings', archived: true);
        $after = $this->putJson('/api/budget/tree', ['stateVersion' => $version, 'mainEnvelopeId' => 'food', 'nodes' => $moved])
            ->assertOk()->json();
        self::assertSame('Квартира', array_column($after['tree'], 'name', 'id')['rent']);
        self::assertSame(0, array_column($after['tree'], 'depth', 'id')['rent']);
        self::assertSame(1_500_000, array_column($after['tree'], 'totals', 'id')['rent']['bankPlan']);
    }

    public function testC1IsCommittedAsOneOperationAndShownWithActions(): void
    {
        $this->ownerWithEnvelopes();
        $form = $this->c1();

        // Предпросмотр ничего не записывает.
        $preview = $this->postJson('/api/budget/documents/preview', ['form' => $form])->assertOk()->json();
        self::assertTrue($preview['valid']);
        self::assertSame(0, $preview['document']['totals']['remaining']);
        self::assertSame(500_000, $preview['document']['actions']['withdrawFromAtm']);
        self::assertSame(1, DB::table('documents')->count());

        $this->commit($form)->assertStatus(201)->assertJson(['number' => 2, 'repeated' => false]);

        $balances = $this->balances();
        self::assertSame(2_000_000, $balances['main']['bankPlan']);
        self::assertSame(500_000, $balances['goal']['bankPlan']);
        self::assertSame(600_000, $balances['a']['cashPlan']);
        self::assertSame(400_000, $balances['b']['cashPlan']);

        $document = $this->getJson('/api/budget/documents/2')->assertOk()->json();
        self::assertTrue($document['isLast']);
        self::assertSame(3_500_000, $document['document']['totals']['income']);
        self::assertSame(0, $document['document']['actions']['depositToAtm']);
        self::assertSame(2_000_000, $document['document']['actions']['mainLeavePlan']);
        $kinds = array_column($document['plan']['actions'], 'kind');
        self::assertContains('withdraw_cash', $kinds);
        self::assertContains('transfer_to_goal', $kinds);
        self::assertNotContains('deposit_cash', $kinds);
        self::assertSame('30 000', $document['form']['receipts'][0]['amount']);
        self::assertSame('Продукты', array_column($document['tree'], 'name', 'id')['main']);

        $history = $this->getJson('/api/budget/documents')->assertOk()->json('documents');
        self::assertSame(['initial', 'full'], array_column($history, 'type'));
        self::assertSame([false, true], array_column($history, 'isLast'));
        self::assertSame([0, 3_500_000], array_column($history, 'income'));
        // Источники запоминаются для следующего листа.
        self::assertSame(['Работа', 'Подработка'], $this->budget()['sources']);
        self::assertSame(['plus' => 600_000, 'transfer' => 0], $this->budget()['habits']['a']);
    }

    public function testDocumentThatBreaksTheRulesIsRejectedAndNothingIsWritten(): void
    {
        $this->ownerWithEnvelopes();
        $before = (array) DB::table('budgets')->sole();

        // C1: распределено 34 500 или 35 500 — фиксация запрещена.
        foreach (['3500' => 50_000, '4500' => -50_000] as $plus => $left) {
            $response = $this->commit($this->c1((string) $plus))->assertStatus(422);
            $response->assertJsonPath('code', 'document_rejected');
            $response->assertJsonPath('violations.0', [
                'code' => 'not_fully_distributed', 'envelopeId' => null, 'place' => null, 'amount' => $left, 'detail' => null,
            ]);
        }
        // Предпросмотр показывает нарушение и остаток к распределению, но списка действий не строит.
        $preview = $this->postJson('/api/budget/documents/preview', ['form' => $this->c1('3500')])->assertOk()->json();
        self::assertFalse($preview['valid']);
        self::assertNull($preview['plan']);
        self::assertSame(50_000, $preview['document']['totals']['remaining']);
        self::assertSame('not_fully_distributed', $preview['violations'][0]['code']);
        // Ошибка записи суммы указывает на поле, а не на правило бюджета.
        $broken = $this->c1();
        $broken['rows'][2]['plus'] = '6000,555';
        $this->commit($broken)->assertStatus(422)
            ->assertJsonPath('formErrors.0', ['path' => 'rows.2.plus', 'code' => 'too_many_decimals'])
            ->assertJsonPath('violations', []);
        // Минус в остатке (C19), перерасход конверта и дата в будущем.
        $negative = $this->c1();
        $negative['rows'][2]['cash'] = ['status' => 'entered', 'amount' => '-4000'];
        $this->commit($negative)->assertStatus(422)->assertJsonFragment(['code' => 'negative_balance_entered']);
        $future = $this->c1();
        $future['date'] = '2099-01-01';
        $this->commit($future)->assertStatus(422)->assertJsonFragment(['code' => 'date_in_future']);
        // Первый документ уже есть: вторая начальная ревизия не принимается.
        $this->commit($this->form('initial', [], [self::row('a', cash: '500')]))
            ->assertStatus(422)->assertJsonFragment(['code' => 'initial_not_first']);

        self::assertEquals($before, (array) DB::table('budgets')->sole());
        self::assertSame(1, DB::table('documents')->count());
        // Отклонённый ввод не попадает в журнал.
        self::assertSame('', (string) file_get_contents($this->logFile()));
    }

    public function testAmountsInHundredsGetNotesOf200And100AndFiftiesAreRejected(): void
    {
        $this->ownerWithEnvelopes();
        // Пришло 12 350 ₽ на карту: наличными 2 300 и 400, цели 5 000, на счёте остаётся 4 650.
        $form = $this->form('full', [self::income('12 350')], [
            self::row('main', '4650', '4650', bank: '12350'),
            self::row('goal', '5000', '5000'),
            self::row('a', '2300'),
            self::row('b', '400'),
        ]);

        // Наличные с полтинником купюрами не разложить: 2 350 отклоняется, ничего не записано.
        $odd = $form;
        $odd['rows'][0]['plus'] = $odd['rows'][0]['transfer'] = '4600';
        $odd['rows'][2]['plus'] = '2350';
        $codes = array_column($this->commit($odd)->assertStatus(422)->json('violations'), 'envelopeId', 'code');
        self::assertSame(['cash_not_multiple_of_step' => 'a', 'atm_not_multiple_of_step' => null], $codes);
        self::assertSame(1, DB::table('documents')->count());

        // Суммы, кратные 100 ₽, записываются: прежний шаг 500 ₽ не действует.
        $this->commit($form)->assertStatus(201)->assertJsonPath('number', 2);
        $balances = $this->balances();
        self::assertSame(230_000, $balances['a']['cashPlan']);
        self::assertSame(40_000, $balances['b']['cashPlan']);
        self::assertSame(465_000, $balances['main']['bankPlan']);

        $document = $this->getJson('/api/budget/documents/2')->assertOk()->json();
        self::assertSame(270_000, $document['document']['actions']['withdrawFromAtm']);
        $actions = $document['plan']['actions'];
        $withdraw = $actions[array_search('withdraw_cash', array_column($actions, 'kind'), true)];
        self::assertSame(['2000' => 1, '200' => 3, '100' => 1], $withdraw['notes']);
        $put = array_column(array_filter($actions, static fn (array $a): bool => $a['kind'] === 'put_into_envelope'), 'newNotes', 'envelopeId');
        self::assertSame(['a' => ['2000' => 1, '200' => 1, '100' => 1], 'b' => ['200' => 2]], $put);
        self::assertSame([], $document['plan']['notes']['issues']);
        self::assertNull($document['plan']['notes']['exchange']);
        self::assertTrue($document['plan']['matchesSheet']);

        // Сверка округляет до 100 ₽: в конверте насчитали 2 360, по плану 2 400, точная сумма хранится рядом.
        $revision = $this->form('revision', [], [
            self::row('main'), self::row('goal'), self::row('a', cash: '2360'), self::row('b'),
        ]);
        $this->commit($revision)->assertStatus(201)->assertJsonPath('number', 3);
        $balances = $this->balances();
        self::assertSame(240_000, $balances['a']['cashPlan']);
        self::assertSame(236_000, $balances['a']['cashExact']);

        // Банкомат без купюр мельче 500 ₽: лист считается, но честно говорит про размен и про сумму, которую не выдадут.
        $coarse = $this->form('full', [self::income('2 700')], [
            self::row('main', bank: '7350'), self::row('goal'), self::row('a', '2300'), self::row('b', '400'),
        ]);
        $coarse['notes'] = ['atmDenominations' => [5000, 2000, 1000, 500], 'released' => [], 'receipts' => []];
        $preview = $this->postJson('/api/budget/documents/preview', ['form' => $coarse])->assertOk()->json();
        self::assertTrue($preview['valid']);
        self::assertSame(['exchange_needed', 'atm_amount_unavailable'], array_column($preview['plan']['notes']['issues'], 'code'));
        self::assertSame(['2000' => 1], $preview['plan']['notes']['atmWithdraw']);
        self::assertSame(['200' => 3, '100' => 1], $preview['plan']['notes']['exchange']['receive']);
        // В листе названы все шесть номиналов и мелкие купюры наличного поступления: размен не нужен.
        $all = $this->form('full', [self::income('2 700', 'cash')], [
            self::row('main'), self::row('goal'), self::row('a', '2300'), self::row('b', '400'),
        ]);
        $all['notes'] = [
            'atmDenominations' => [5000, 2000, 1000, 500, 200, 100],
            'released' => [],
            'receipts' => ['0' => ['2000' => 1, '200' => 3, '100' => 1]],
        ];
        $preview = $this->postJson('/api/budget/documents/preview', ['form' => $all])->assertOk()->json();
        self::assertTrue($preview['valid']);
        self::assertSame([], $preview['formErrors'] ?? []);
        self::assertSame([], $preview['plan']['notes']['issues']);
        self::assertSame([], $preview['plan']['notes']['atmWithdraw']);
        self::assertSame(
            ['a' => ['2000' => 1, '200' => 1, '100' => 1], 'b' => ['200' => 2]],
            array_column($preview['plan']['notes']['rows'], 'putInExisting', 'envelopeId'),
        );
        self::assertSame(3, DB::table('documents')->count());
    }

    public function testRepeatedRequestDoesNotCreateASecondDocument(): void
    {
        $this->ownerWithEnvelopes();
        $key = (string) Str::uuid();
        $version = $this->version();

        $first = $this->commit($this->c1(), $key, $version)->assertStatus(201)->json();
        // Ответ потерялся, браузер повторяет тот же запрос с той же меткой и прежней версией.
        $second = $this->commit($this->c1(), $key, $version)->assertOk()->json();

        self::assertSame(['number' => 2, 'stateVersion' => $version + 1, 'repeated' => false], $first);
        self::assertSame(['number' => 2, 'stateVersion' => $version + 1, 'repeated' => true], $second);
        self::assertSame(2, DB::table('documents')->count());
        self::assertSame(2_000_000, $this->balances()['main']['bankPlan']);
        self::assertSame(3_500_000, array_sum(array_column($this->getJson('/api/budget/documents')->json('documents'), 'income')));

        // Метка запроса обязательна и должна быть случайной меткой, а не произвольным текстом.
        $this->postJson('/api/budget/documents', ['form' => $this->c1(), 'stateVersion' => $version + 1])
            ->assertStatus(422)->assertJsonValidationErrors('requestKey');
        $this->commit($this->c1(), 'not-a-uuid')->assertStatus(422)->assertJsonValidationErrors('requestKey');
    }

    public function testSecondTabWithOldStateGetsAWarning(): void
    {
        $this->ownerWithEnvelopes();
        $stale = $this->version();
        $this->commit($this->c1())->assertStatus(201);

        // Вторая вкладка открыта до фиксации и пытается записать свой лист и своё дерево.
        $this->commit($this->c1(), version: $stale)->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->putJson('/api/budget/tree', ['stateVersion' => $stale, 'mainEnvelopeId' => 'main', 'nodes' => []])
            ->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $this->deleteJson('/api/budget/documents/2', ['stateVersion' => $stale, 'requestKey' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        $record = DB::table('documents')->where('number', 2)->value('record');
        $this->putJson('/api/budget/documents/2', ['form' => $this->c1(), 'stateVersion' => $stale, 'requestKey' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('code', 'state_conflict');
        self::assertSame($record, DB::table('documents')->where('number', 2)->value('record'));

        self::assertSame(2, DB::table('documents')->count());
        self::assertSame(2_000_000, $this->balances()['main']['bankPlan']);
    }

    public function testC14LastDocumentCanBeChangedAndEarlierOnesCannot(): void
    {
        $this->ownerWithEnvelopes();
        // Ошибочный ввод: 5 000 в банк и 30 000 наличными, действие «внести 20 000».
        $wrong = $this->form('full', [self::income('5 000'), self::income('30 000', 'cash', source: 'Подработка')], [
            self::row('main', '20000', '20000', bank: '5000'),
            self::row('goal', '5000', '5000'),
            self::row('a', '6000'),
            self::row('b', '4000'),
        ]);
        $this->commit($wrong)->assertStatus(201)->assertJsonPath('number', 2);
        self::assertSame(2_000_000, $this->getJson('/api/budget/documents/2')->json('document.actions.depositToAtm'));

        // Предпросмотр новой версии считает от состояния до документа.
        $preview = $this->postJson('/api/budget/documents/preview', ['form' => $this->c1(), 'replaces' => 2])->assertOk()->json();
        self::assertTrue($preview['valid']);
        self::assertSame(500_000, $preview['document']['actions']['withdrawFromAtm']);

        $key = (string) Str::uuid();
        $version = $this->version();
        $oldRecord = DB::table('documents')->where('number', 2)->value('record');
        $this->putJson('/api/budget/documents/2', ['form' => $this->c1(), 'stateVersion' => $version, 'requestKey' => $key])
            ->assertOk()->assertJson(['number' => 2, 'repeated' => false]);
        // Прежняя версия, возвращённая на место прямо в базе, не открывается: откат заметен.
        $newRecord = DB::table('documents')->where('number', 2)->value('record');
        self::assertNotSame($oldRecord, $newRecord);
        DB::table('documents')->where('number', 2)->update(['record' => $oldRecord]);
        $this->getJson('/api/budget/documents/2')->assertStatus(500)->assertJsonPath('code', 'integrity');
        $this->getJson('/api/budget/documents')->assertStatus(500)->assertJsonPath('code', 'integrity');
        DB::table('documents')->where('number', 2)->update(['record' => $newRecord]);
        // Повтор запроса изменения ничего не меняет.
        $this->putJson('/api/budget/documents/2', ['form' => $this->c1(), 'stateVersion' => $version, 'requestKey' => $key])
            ->assertOk()->assertJson(['number' => 2, 'repeated' => true, 'stateVersion' => $version + 1]);

        // В истории один документ, доход 35 000, действие «снять 5 000». Прежняя версия не хранится.
        $history = $this->getJson('/api/budget/documents')->json('documents');
        self::assertCount(2, $history);
        self::assertSame(3_500_000, $history[1]['income']);
        $document = $this->getJson('/api/budget/documents/2')->json();
        self::assertSame(500_000, $document['document']['actions']['withdrawFromAtm']);
        self::assertSame(0, $document['document']['actions']['depositToAtm']);
        self::assertSame('30 000', $document['form']['receipts'][0]['amount']);
        self::assertSame(2, DB::table('documents')->count());
        $balances = $this->balances();
        self::assertSame(2_000_000, $balances['main']['bankPlan']);
        self::assertSame(1_000_000, $balances['a']['cashPlan'] + $balances['b']['cashPlan']);

        // После фиксации следующего документа предыдущий изменить и удалить нельзя.
        $this->commit($this->form('quick', [self::income('1 000', credited: false)], [
            ['envelopeId' => 'a', 'plus' => '1000', 'transfer' => '0'],
        ]))->assertStatus(201)->assertJsonPath('number', 3);
        $frozen = (array) DB::table('documents')->where('number', 2)->sole();
        $this->putJson('/api/budget/documents/2', ['form' => $wrong, 'stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('code', 'document_immutable');
        $this->deleteJson('/api/budget/documents/2', ['stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('code', 'document_immutable');
        $this->postJson('/api/budget/documents/preview', ['form' => $wrong, 'replaces' => 2])
            ->assertStatus(409)->assertJsonPath('code', 'document_immutable');
        self::assertEquals($frozen, (array) DB::table('documents')->where('number', 2)->sole());
        self::assertFalse($this->getJson('/api/budget/documents/2')->json('isLast'));
    }

    public function testDatabaseItselfProtectsEarlierDocuments(): void
    {
        $this->ownerWithEnvelopes();
        $this->commit($this->c1())->assertStatus(201);
        $budgetId = Budget::query()->sole()->id;
        $first = DB::table('documents')->where('number', 1)->sole();
        $attempt = function (callable $change): void {
            try {
                // Вложенная транзакция: отказ базы не должен оборвать транзакцию теста.
                DB::transaction($change);
                self::fail('База приняла запрещённое изменение');
            } catch (QueryException $exception) {
                self::assertStringContainsString('documents:', $exception->getMessage());
            }
        };

        // В обход приложения, прямо в базе: изменить и удалить не последний документ нельзя.
        $attempt(fn () => DB::table('documents')->where('id', $first->id)->update(['record' => 'x']));
        $attempt(fn () => DB::table('documents')->where('id', $first->id)->delete());
        // Вставить документ в середину или с пропуском номера нельзя, перенумеровать — тоже.
        $row = ['budget_id' => $budgetId, 'request_key' => (string) Str::uuid(), 'record' => 'x'];
        $attempt(fn () => DB::table('documents')->insert($row + ['id' => (string) Str::uuid(), 'number' => 5]));
        $attempt(fn () => DB::table('documents')->insert($row + ['id' => (string) Str::uuid(), 'number' => 1]));
        $attempt(fn () => DB::table('documents')->where('number', 2)->update(['number' => 7]));

        self::assertEquals($first, DB::table('documents')->where('number', 1)->sole());
        self::assertSame([1, 2], DB::table('documents')->orderBy('number')->pluck('number')->all());
        // Последний документ менять можно: так работает изменение и удаление через приложение.
        self::assertSame(1, DB::table('documents')->where('number', 2)->update(['updated_at' => now()]));
    }

    public function testDeletingTheLastDocumentRestoresBalances(): void
    {
        $this->ownerWithEnvelopes();
        $this->commit($this->c1())->assertStatus(201);
        $key = (string) Str::uuid();
        $version = $this->version();

        // Удалить можно только последний.
        $this->deleteJson('/api/budget/documents/1', ['stateVersion' => $version, 'requestKey' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('code', 'document_immutable');
        $this->deleteJson('/api/budget/documents/2', ['stateVersion' => $version, 'requestKey' => $key])
            ->assertOk()->assertJson(['number' => 2, 'repeated' => false]);
        // Повтор после потери связи отвечает так же и ничего больше не удаляет.
        $this->deleteJson('/api/budget/documents/2', ['stateVersion' => $version, 'requestKey' => $key])
            ->assertOk()->assertJson(['number' => 2, 'repeated' => true]);

        self::assertSame(1, DB::table('documents')->count());
        foreach ($this->balances() as $totals) {
            self::assertSame(0, array_sum($totals));
        }
        self::assertSame([], $this->budget()['sources']);
        $this->getJson('/api/budget/documents/2')->assertStatus(404);
        $this->getJson('/api/budget/documents/abc')->assertStatus(404);
        $this->getJson('/api/budget/documents/0')->assertStatus(404);
        // Номер освободился: следующий документ снова второй.
        $this->commit($this->c1())->assertStatus(201)->assertJsonPath('number', 2);
        self::assertSame(2_000_000, $this->balances()['main']['bankPlan']);
    }

    public function testEnvelopeUsedOnlyInDeletedDocumentCanBeRemoved(): void
    {
        $this->ownerWithEnvelopes();
        $budget = $this->budget();
        $keep = static fn (array $node): array => array_intersect_key($node, array_flip(['id', 'kind', 'name', 'parentId', 'type', 'archived']));
        $nodes = [...array_map($keep, $budget['tree']), self::envelope('c', 'Подарки', 'future')];
        $this->putJson('/api/budget/tree', ['stateVersion' => $budget['stateVersion'], 'mainEnvelopeId' => 'main', 'nodes' => $nodes])
            ->assertOk()->assertJsonPath('tree.4.used', false);
        $this->commit($this->form('quick', [self::income('2 000', 'cash', source: 'Подработка')], [
            ['envelopeId' => 'c', 'plus' => '2000', 'transfer' => '0'],
        ]))->assertStatus(201)->assertJsonPath('number', 2);
        self::assertTrue($this->budget()['tree'][4]['used']);
        // Пока документ есть, конверт убрать нельзя.
        $this->putJson('/api/budget/tree', ['stateVersion' => $this->version(), 'mainEnvelopeId' => 'main', 'nodes' => array_slice($nodes, 0, 4)])
            ->assertStatus(422)->assertJsonPath('errors.0', ['code' => 'used_envelope_removed', 'nodeId' => 'c']);

        $this->deleteJson('/api/budget/documents/2', ['stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertOk();

        self::assertFalse($this->budget()['tree'][4]['used']);
        $after = $this->putJson('/api/budget/tree', ['stateVersion' => $this->version(), 'mainEnvelopeId' => 'main', 'nodes' => array_slice($nodes, 0, 4)])
            ->assertOk()->json();
        self::assertSame(['main', 'goal', 'a', 'b'], array_column($after['tree'], 'id'));
        // Основной конверт закреплён, пока есть документы, и свободен после удаления первого.
        $this->putJson('/api/budget/tree', ['stateVersion' => $this->version(), 'mainEnvelopeId' => 'a', 'nodes' => array_slice($nodes, 0, 4)])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'main_changed');
        $this->deleteJson('/api/budget/documents/1', ['stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertOk();
        $this->putJson('/api/budget/tree', ['stateVersion' => $this->version(), 'mainEnvelopeId' => 'a', 'nodes' => array_slice($nodes, 0, 4)])
            ->assertOk()->assertJsonPath('mainEnvelopeId', 'a');
    }

    public function testArchivedEnvelopeComesBackWhenItsMoneyReturns(): void
    {
        $this->ownerWithEnvelopes();
        $this->commit($this->c1())->assertStatus(201);
        // Ревизия высвобождает все деньги конверта «b» в пользу «a».
        $this->commit($this->form('revision', [], [
            self::row('main'), self::row('goal'), self::row('a', '4000'), self::row('b', '-4000'),
        ]))->assertStatus(201)->assertJsonPath('number', 3);
        $budget = $this->budget();
        $nodes = array_map(
            static fn (array $node): array => array_intersect_key($node, array_flip(['id', 'kind', 'name', 'parentId', 'type', 'archived'])),
            $budget['tree'],
        );
        $nodes[3]['archived'] = true;
        $this->putJson('/api/budget/tree', ['stateVersion' => $budget['stateVersion'], 'mainEnvelopeId' => 'main', 'nodes' => $nodes])
            ->assertOk();
        self::assertTrue(array_column($this->budget()['tree'], 'archived', 'id')['b']);
        // Архивного конверта на листе нет.
        $this->commit($this->form('revision', [], [self::row('b', '500'), self::row('a', '-500')]))
            ->assertStatus(422)->assertJsonFragment(['code' => 'unknown_envelope']);

        // Последний документ удалён: деньги вернулись в конверт, и он сам вышел из архива.
        $this->deleteJson('/api/budget/documents/3', ['stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertOk();

        $after = $this->budget();
        self::assertFalse(array_column($after['tree'], 'archived', 'id')['b']);
        self::assertSame(400_000, array_column($after['tree'], 'totals', 'id')['b']['cashPlan']);
        self::assertSame(1_000_000, $after['total']['cashPlan']);
    }

    public function testHistoryKeepsOriginalNamesAfterRename(): void
    {
        $this->ownerWithEnvelopes();
        $this->commit($this->c1())->assertStatus(201);
        $budget = $this->budget();
        $nodes = array_map(
            static fn (array $node): array => array_intersect_key($node, array_flip(['id', 'kind', 'name', 'parentId', 'type', 'archived'])),
            $budget['tree'],
        );
        $nodes[2]['name'] = 'Дача';
        $this->putJson('/api/budget/tree', ['stateVersion' => $budget['stateVersion'], 'mainEnvelopeId' => 'main', 'nodes' => $nodes])
            ->assertOk();

        self::assertSame('Дача', array_column($this->budget()['tree'], 'name', 'id')['a']);
        self::assertSame('Дом', array_column($this->getJson('/api/budget/documents/2')->json('tree'), 'name', 'id')['a']);
    }

    public function testFailureInTheMiddleLeavesNoPartialRecord(): void
    {
        $this->ownerWithEnvelopes();
        $budget = (array) DB::table('budgets')->sole();
        $this->putJson('/api/budget/draft', ['draft' => ['step' => 'rows']])->assertOk();

        // Сбой после того, как документ и новые остатки уже отправлены в базу, но операция не завершена.
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'update "budgets"')) {
                throw new \RuntimeException('сбой посреди фиксации');
            }
        });
        $this->commit($this->c1(), version: $budget['state_version'])->assertStatus(500);
        DB::getEventDispatcher()->forget(\Illuminate\Database\Events\QueryExecuted::class);

        self::assertSame(1, DB::table('documents')->count());
        self::assertEquals($budget, (array) DB::table('budgets')->sole());
        self::assertSame(1, DB::table('drafts')->count());
        // После сбоя тот же ввод фиксируется обычным образом.
        $this->commit($this->c1())->assertStatus(201)->assertJsonPath('number', 2);
        self::assertSame(0, DB::table('drafts')->count());
    }

    public function testKeyServiceOutageDuringCommitWritesNothing(): void
    {
        $this->ownerWithEnvelopes();
        $version = $this->version();
        $budget = (array) DB::table('budgets')->sole();

        $this->breakKeyService();
        $this->commit($this->c1(), version: $version)->assertStatus(503)->assertJsonPath('code', 'keys_unavailable');
        $this->postJson('/api/budget/documents/preview', ['form' => $this->c1()])->assertStatus(503);
        $this->getJson('/api/budget/documents')->assertStatus(503);
        $this->putJson('/api/budget/draft', ['draft' => ['a' => 1]])->assertStatus(503);

        self::assertSame(1, DB::table('documents')->count());
        self::assertSame(0, DB::table('drafts')->count());
        self::assertEquals($budget, (array) DB::table('budgets')->sole());

        $this->restoreKeyService();
        $this->commit($this->c1(), version: $version)->assertStatus(201);
    }

    public function testOwnersDoNotSeeEachOthersDocumentsAndDrafts(): void
    {
        $this->browser('a')->ownerWithEnvelopes('a@example.test');
        $this->commit($this->c1())->assertStatus(201);
        $this->putJson('/api/budget/draft', ['draft' => ['owner' => 'a']])->assertOk();
        $this->browser('b')->ownerWithEnvelopes('b@example.test');

        // У второго владельца свой документ № 1 и нет документа № 2, хотя у первого он есть.
        $this->getJson('/api/budget/documents/2')->assertStatus(404);
        self::assertCount(1, $this->getJson('/api/budget/documents')->json('documents'));
        self::assertSame(0, $this->getJson('/api/budget/documents/1')->json('document.totals.income'));
        $this->getJson('/api/budget/draft')->assertOk()->assertExactJson(['draft' => null]);
        // Изменить или удалить чужой документ по номеру нельзя: номер ищется только в своём бюджете.
        $this->putJson('/api/budget/documents/2', ['form' => $this->c1(), 'stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertStatus(404);
        $this->deleteJson('/api/budget/documents/2', ['stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])
            ->assertStatus(404);
        // Метка запроса первого владельца не открывает его документ второму.
        $foreignKey = DB::table('documents')->where('number', 2)->value('request_key');
        $this->commit($this->c1(), $foreignKey)->assertStatus(201)->assertJson(['number' => 2, 'repeated' => false]);

        // Запись документа, перенесённая в чужой бюджет прямо в базе, не открывается.
        $budgetOf = static fn (string $email): string => Budget::query()
            ->where('user_id', User::query()->where('email', $email)->value('id'))->value('id');
        $recordA = DB::table('documents')->where('budget_id', $budgetOf('a@example.test'))->where('number', 2)->value('record');
        self::assertSame(1, DB::table('documents')->where('budget_id', $budgetOf('b@example.test'))->where('number', 2)
            ->update(['record' => $recordA]));
        $this->getJson('/api/budget/documents/2')->assertStatus(500)->assertJsonPath('code', 'integrity');

        $this->browser('a');
        self::assertSame(3_500_000, $this->getJson('/api/budget/documents/2')->assertOk()->json('document.totals.income'));
        $this->getJson('/api/budget/draft')->assertOk()->assertExactJson(['draft' => ['owner' => 'a']]);
    }

    public function testDraftIsKeptEncryptedUntilCommit(): void
    {
        $this->ownerWithEnvelopes();
        $draft = ['requestKey' => (string) Str::uuid(), 'form' => $this->c1(), 'cursor' => ['row' => 2, 'column' => 'plus']];

        $this->getJson('/api/budget/draft')->assertOk()->assertExactJson(['draft' => null]);
        $this->putJson('/api/budget/draft', ['draft' => $draft])->assertOk();
        $draft['cursor']['row'] = 3;
        $this->putJson('/api/budget/draft', ['draft' => $draft])->assertOk();
        $this->getJson('/api/budget/draft')->assertOk()->assertExactJson(['draft' => $draft]);
        self::assertSame(2, (int) DB::table('drafts')->sole()->version);
        self::assertStringNotContainsString('Подработка', (string) base64_decode(DB::table('drafts')->sole()->record));
        // Черновик не меняет версию бюджета: он не мешает другим действиям.
        $version = $this->version();
        $this->putJson('/api/budget/draft', ['draft' => $draft])->assertOk();
        self::assertSame($version, $this->version());
        $this->putJson('/api/budget/draft', ['draft' => ['big' => str_repeat('я', 150_000)]])->assertStatus(422);

        // Старая запись черновика, возвращённая на место, не читается.
        $old = DB::table('drafts')->sole()->record;
        $this->putJson('/api/budget/draft', ['draft' => $draft])->assertOk();
        $fresh = DB::table('drafts')->sole()->record;
        DB::table('drafts')->update(['record' => $old]);
        $this->getJson('/api/budget/draft')->assertStatus(500)->assertJsonPath('code', 'integrity');
        DB::table('drafts')->update(['record' => $fresh]);

        $this->commit($this->c1())->assertStatus(201);
        $this->getJson('/api/budget/draft')->assertOk()->assertExactJson(['draft' => null]);
        $this->putJson('/api/budget/draft', ['draft' => $draft])->assertOk();
        $this->deleteJson('/api/budget/draft')->assertOk();
        self::assertSame(0, DB::table('drafts')->count());
    }

    public function testNamesAndAmountsAreNotReadableInDatabaseOrLog(): void
    {
        $user = $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $this->today = $this->budget()['today'];
        // Приметные названия и суммы: если они найдутся в базе или журнале, данные лежат открыто.
        $this->putJson('/api/budget/tree', ['stateVersion' => 1, 'mainEnvelopeId' => 'main', 'nodes' => [
            self::group('grp', 'МЕТКА-ГРУППА-4815'),
            self::envelope('main', 'МЕТКА-ОСНОВНОЙ-1623', 'current', 'grp'),
            self::envelope('goal', 'МЕТКА-ЦЕЛЬ-4248', 'savings'),
        ]])->assertOk();
        $this->commit($this->form('initial', [], [self::row('main', bank: '77123,45'), self::row('goal', cash: '66500')]))
            ->assertStatus(201);
        $form = $this->form('full', [self::income('91 357,00', credited: false, source: 'МЕТКА-ИСТОЧНИК-0815')], [
            self::row('main', '41357', '41357'),
            self::row('goal', '50000', '50000', withdrawals: [
                ['place' => 'cash', 'kind' => 'storage', 'amount' => '13500', 'purpose' => 'МЕТКА-НАЗНАЧЕНИЕ-2342'],
            ]),
        ]);
        $form['note'] = 'МЕТКА-ЗАМЕТКА-1516';
        $form['rows'][1]['note'] = 'МЕТКА-СТРОКА-0042';
        $this->putJson('/api/budget/draft', ['draft' => ['form' => $form]])->assertOk();
        $this->putJson('/api/budget/draft', ['draft' => ['form' => $form, 'saved' => 2]])->assertOk();
        // Отклонённые попытки тоже не должны оставлять следов.
        $rejected = $form;
        $rejected['rows'][0]['plus'] = '41356';
        $this->commit($rejected)->assertStatus(422);
        $this->postJson('/api/budget/documents/preview', ['form' => $form])->assertOk()->assertJsonPath('valid', true);
        $this->putJson('/api/budget/draft', ['draft' => ['form' => $form]])->assertOk();
        self::assertSame(1, DB::table('drafts')->count());
        $this->commit($form)->assertStatus(201)->assertJsonPath('number', 2);
        $this->putJson('/api/budget/draft', ['draft' => ['form' => $form]])->assertOk();
        $this->getJson('/api/budget/documents/2')->assertOk()->assertJsonPath('document.totals.income', 9_135_700)
            ->assertJsonPath('document.rows.1.note', 'МЕТКА-СТРОКА-0042');

        $dump = '';
        foreach (['users', 'budgets', 'documents', 'drafts', 'sessions', 'cache', 'password_reset_tokens'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $dump .= json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                foreach ((array) $row as $value) {
                    $decoded = is_string($value) ? base64_decode($value, true) : false;
                    $dump .= ($decoded === false ? '' : $decoded) . "\n";
                }
            }
        }
        $log = (string) file_get_contents($this->logFile());
        $markers = [
            'МЕТКА', 'ГРУППА-4815', 'ОСНОВНОЙ-1623', 'ЦЕЛЬ-4248', 'ИСТОЧНИК-0815', 'НАЗНАЧЕНИЕ-2342', 'ЗАМЕТКА-1516', 'СТРОКА-0042',
            '77123', '7712345', '66500', '6650000', '91 357', '91357', '9135700', '41357', '13500', '1350000',
            'storage', 'envelopeId', 'atmDenominations', 'withdrawals',
        ];
        foreach ($markers as $marker) {
            self::assertStringNotContainsString($marker, $dump, 'В базе найдено открытое значение: ' . $marker);
            self::assertStringNotContainsString($marker, $log, 'В журнале найдено значение: ' . $marker);
        }
        // Открыты только служебные поля документа.
        self::assertSame(
            ['id', 'budget_id', 'number', 'request_key', 'record', 'created_at', 'updated_at'],
            array_keys((array) DB::table('documents')->where('number', 2)->sole()),
        );
        self::assertSame(2, DB::table('documents')->where('budget_id', Budget::query()->where('user_id', $user->id)->value('id'))->count());
    }

    public function testMissingDocumentRowIsNoticed(): void
    {
        $this->ownerWithEnvelopes();
        $this->commit($this->c1())->assertStatus(201);

        // Последний документ удалён прямо в базе, в обход приложения: учёт в зашифрованном состоянии не сходится.
        DB::table('documents')->where('number', 2)->delete();

        $this->getJson('/api/budget/documents')->assertStatus(500)->assertJsonPath('code', 'integrity');
    }
}

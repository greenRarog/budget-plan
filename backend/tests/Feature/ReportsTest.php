<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Отчёты через сервер (R10): дайджесты за месяц, квартал, год и всё время, остатки по типам
 * и ход накоплений. Числа посчитаны вручную на вымышленном бюджете.
 *
 * 01.04 начальные остатки: счёт 10 000, дом 4 000 наличными, накопления 30 000 в банке, резерв 5 000 наличными.
 * 10.04 раскладка 65 000: счёту 20 000, дому 25 000, накоплениям 15 000, резерву 5 000;
 *       в сейф 1 000 из дома и 3 000 из резерва.
 * 05.05 ревизия: на счёте 28 040,50, в доме 9 000; из сейфа вернулись 2 000 в дом, из дома 1 500 на поездку.
 */
final class ReportsTest extends TestCase
{
    use BuildsBudget;
    use ThreeSheetBudget;

    protected function setUp(): void
    {
        parent::setUp();
        // Листы датируются прошлыми месяцами, поэтому «сегодня» закреплено. Часы переведены вперёд:
        // при переводе назад тестовый «браузер» счёл бы cookie просроченными.
        $this->travelTo('2027-06-15 12:00:00');
    }

    public function testMonthDigestsMatchTheHandCalculation(): void
    {
        $this->threeSheets();

        $april = $this->digest('month', 2027, 4);
        self::assertSame(['kind' => 'month', 'year' => 2027, 'index' => 4, 'from' => '2027-04-01', 'to' => '2027-04-30'], $april['period']);
        self::assertSame(['first' => '2027-04-01', 'last' => '2027-05-05'], $april['range']);
        self::assertSame('2027-06-15', $april['today']);
        self::assertSame(
            [['number' => 1, 'date' => '2027-04-01', 'type' => 'initial'], ['number' => 2, 'date' => '2027-04-10', 'type' => 'full']],
            $april['documents'],
        );
        self::assertSame(6_500_000, $april['income']);
        self::assertSame(0, $april['storageReturns']);
        self::assertSame(6_500_000, $april['allocated']);
        self::assertSame(
            [
                ['kind' => 'income', 'source' => 'Работа', 'amount' => 6_000_000],
                ['kind' => 'income', 'source' => 'Подработка', 'amount' => 500_000],
            ],
            $april['sources'],
        );
        // Выделено — в порядке листа, с группой и типом. Конверт без пополнения не показан.
        self::assertSame(
            [
                ['envelopeId' => 'main', 'name' => 'Продукты', 'path' => [], 'type' => 'current', 'amount' => 2_000_000],
                ['envelopeId' => 'savings', 'name' => 'Накопления', 'path' => ['Цели'], 'type' => 'savings', 'amount' => 1_500_000],
                ['envelopeId' => 'reserve', 'name' => 'Резерв', 'path' => [], 'type' => 'reserve', 'amount' => 500_000],
                ['envelopeId' => 'home', 'name' => 'Дом', 'path' => [], 'type' => 'current', 'amount' => 2_500_000],
            ],
            $april['allocatedByEnvelope'],
        );
        self::assertSame($april['allocated'], array_sum(array_column($april['allocatedByEnvelope'], 'amount')));
        self::assertSame(400_000, $april['withdrawnToStorage']);
        self::assertSame(0, $april['withdrawnToTarget']);
        self::assertSame([['kind' => 'storage', 'purpose' => 'Сейф', 'plan' => 400_000, 'actual' => 400_000]], $april['purposes']);
        // Между 01.04 и 10.04 остатки сошлись: оценка есть, и она равна нулю.
        self::assertTrue($april['consumption']['known']);
        self::assertSame(0, $april['consumption']['plan']);
        self::assertCount(1, $april['consumption']['stretches']);
        // Накопления +15 000, резерв 5 000 → 7 000, в сейф 4 000.
        self::assertSame(1_700_000, $april['savedGrowth']);
        self::assertSame(2_100_000, $april['saved']);
        // Баланс периода: 0 + начальные 49 000 + 65 000 − 4 000 = 110 000.
        self::assertNull($april['opening']);
        self::assertSame(4_900_000, $april['initialBalance']);
        self::assertSame(11_000_000, $april['balanceChange']);
        self::assertSame(2, $april['closing']['number']);
        self::assertSame(['plan' => 11_000_000, 'exact' => 11_000_000], $april['closing']['total']);
        self::assertSame(['plan' => 5_200_000, 'exact' => 5_200_000], $april['closing']['saved']);

        $may = $this->digest('month', 2027, 5);
        self::assertSame([['number' => 3, 'date' => '2027-05-05', 'type' => 'revision']], $may['documents']);
        // Возврат из сейфа распределён, но доходом не стал.
        self::assertSame(0, $may['income']);
        self::assertSame(200_000, $may['storageReturns']);
        self::assertSame(200_000, $may['allocated']);
        self::assertSame([['kind' => 'storage_return', 'source' => 'Сейф', 'amount' => 200_000]], $may['sources']);
        self::assertSame([['envelopeId' => 'home', 'name' => 'Дом', 'path' => [], 'type' => 'current', 'amount' => 200_000]], $may['allocatedByEnvelope']);
        self::assertSame(0, $may['withdrawnToStorage']);
        self::assertSame(150_000, $may['withdrawnToTarget']);
        self::assertSame([['kind' => 'target_expense', 'purpose' => 'Поездка', 'plan' => 150_000, 'actual' => 150_000]], $may['purposes']);
        // Потрачено: счёт 30 000 − 28 000 по плану (28 040,50 по факту), дом 28 000 − 9 000.
        self::assertSame(
            [
                'known' => true,
                'plan' => 2_100_000,
                'exact' => 2_095_950,
                'unaccountedInflow' => 0,
                'unaccountedInflowExact' => 0,
                'stretches' => [[
                    'from' => '2027-04-10', 'to' => '2027-05-05', 'plan' => 2_100_000, 'exact' => 2_095_950,
                    'unaccountedInflow' => 0, 'unaccountedInflowExact' => 0, 'skippedPlaces' => 0,
                ]],
            ],
            $may['consumption'],
        );
        self::assertSame(0, $may['savedGrowth']);
        self::assertSame(-200_000, $may['saved']);
        // Баланс периода: 110 000 + 2 000 − 1 500 − 21 000 = 89 500.
        self::assertSame(2, $may['opening']['number']);
        self::assertSame(11_000_000, $may['opening']['total']['plan']);
        self::assertSame(-2_050_000, $may['balanceChange']);
        self::assertSame(['plan' => 8_950_000, 'exact' => 8_954_050], $may['closing']['total']);
        self::assertSame($may['closing']['total']['plan'], $may['opening']['total']['plan'] + $may['balanceChange']);
    }

    public function testQuarterYearAndAllTimeAddUpToTheMonths(): void
    {
        $this->threeSheets();
        $april = $this->digest('month', 2027, 4);
        $may = $this->digest('month', 2027, 5);

        $quarter = $this->digest('quarter', 2027, 2);
        self::assertSame(['kind' => 'quarter', 'year' => 2027, 'index' => 2, 'from' => '2027-04-01', 'to' => '2027-06-30'], $quarter['period']);
        $year = $this->digest('year', 2027);
        self::assertSame(['kind' => 'year', 'year' => 2027, 'index' => null, 'from' => '2027-01-01', 'to' => '2027-12-31'], $year['period']);
        $all = $this->digest('all');
        self::assertSame(['kind' => 'all', 'year' => null, 'index' => null, 'from' => null, 'to' => null], $all['period']);

        foreach ([$quarter, $year, $all] as $digest) {
            self::assertSame(6_500_000, $digest['income']);
            self::assertSame(200_000, $digest['storageReturns']);
            self::assertSame(6_700_000, $digest['allocated']);
            self::assertSame(2_100_000, $digest['consumption']['plan']);
            self::assertSame(2_095_950, $digest['consumption']['exact']);
            self::assertCount(2, $digest['consumption']['stretches']);
            self::assertSame(400_000, $digest['withdrawnToStorage']);
            self::assertSame(150_000, $digest['withdrawnToTarget']);
            self::assertCount(2, $digest['purposes']);
            self::assertCount(3, $digest['sources']);
            self::assertSame(1_900_000, $digest['saved']);
            self::assertCount(3, $digest['documents']);
            self::assertNull($digest['opening']);
            self::assertSame(8_950_000, $digest['closing']['total']['plan']);
            self::assertSame(8_950_000, $digest['balanceChange']);
            foreach (['income', 'allocated', 'saved', 'savedGrowth', 'withdrawnToStorage', 'withdrawnToTarget', 'balanceChange'] as $key) {
                self::assertSame($april[$key] + $may[$key], $digest[$key], $key);
            }
            // Дом получил 25 000 в апреле и 2 000 в мае.
            self::assertSame(2_700_000, array_column($digest['allocatedByEnvelope'], 'amount', 'envelopeId')['home']);
        }

        // Первый квартал и прошлый год пусты, но не падают.
        $before = $this->digest('quarter', 2027, 1);
        self::assertSame([], $before['documents']);
        self::assertSame(0, $before['income']);
        self::assertFalse($before['consumption']['known']);
        self::assertNull($before['opening']);
        self::assertNull($before['closing']);
        self::assertSame([], $this->digest('year', 2026)['documents']);
    }

    public function testStretchIsShownOnlyInThePeriodWhereItEnded(): void
    {
        $this->threeSheets();

        // Отрезок 10 апреля – 5 мая целиком относится к маю.
        $april = $this->digest('month', 2027, 4);
        self::assertSame(['2027-04-10'], array_column($april['consumption']['stretches'], 'to'));
        self::assertSame(0, $april['consumption']['plan']);
        $may = $this->digest('month', 2027, 5);
        self::assertSame(['2027-04-10'], array_column($may['consumption']['stretches'], 'from'));
        self::assertSame(2_100_000, $may['consumption']['plan']);

        // Июнь: листов не было. Данных о расходе нет, остатки те же, что на конец мая.
        $june = $this->digest('month', 2027, 6);
        self::assertFalse($june['consumption']['known']);
        self::assertSame([], $june['consumption']['stretches']);
        self::assertSame([], $june['documents']);
        self::assertSame(0, $june['balanceChange']);
        self::assertSame(3, $june['opening']['number']);
        self::assertSame($june['opening'], $june['closing']);
    }

    public function testNoConsumptionDataBeforeTheFirstPairOfReconciliations(): void
    {
        $this->owner();

        // Листов нет совсем.
        $empty = $this->digest('all');
        self::assertNull($empty['range']);
        self::assertFalse($empty['consumption']['known']);
        self::assertSame([], $this->getJson('/api/budget/dashboard')->assertOk()->json('timeline'));

        // Начальные остатки и быстрое пополнение: сверка всего одна, оценить расход не из чего.
        $this->initial();
        $this->commit($this->form('quick', [self::income('3000', 'cash')], [
            ['envelopeId' => 'home', 'cash' => ['status' => 'skipped'], 'bank' => ['status' => 'skipped'], 'plus' => '3000', 'transfer' => '', 'withdrawals' => []],
        ], '2027-04-20'))->assertStatus(201);

        $april = $this->digest('month', 2027, 4);
        self::assertFalse($april['consumption']['known']);
        self::assertSame(0, $april['consumption']['plan']);
        self::assertSame([], $april['consumption']['stretches']);
        // Выделенное при этом известно: оно не путается с потраченным.
        self::assertSame(300_000, $april['income']);
        self::assertSame(300_000, $april['allocated']);
        // Начальные остатки — не доход.
        self::assertSame(4_900_000, $april['initialBalance']);
        self::assertSame(5_200_000, $april['closing']['total']['plan']);
    }

    public function testTransfersReturnsAndFoundMoneyAreNeitherIncomeNorSpending(): void
    {
        $this->owner();
        $this->initial();
        $this->aprilSheet();
        // Ревизия: 5 000 переложены из дома в отпуск, в резерве нашлось на 500 больше, чем по учёту.
        $this->commit($this->form('revision', [], [
            self::row('main'),
            self::row('trip', '5000'),
            self::row('savings'),
            self::row('reserve', cash: '7500'),
            self::row('home', '-5000'),
        ], '2027-05-05'))->assertStatus(201);

        $may = $this->digest('month', 2027, 5);

        self::assertSame(0, $may['income']);
        self::assertSame(0, $may['allocated']);
        self::assertTrue($may['consumption']['known']);
        self::assertSame(0, $may['consumption']['plan']);
        self::assertSame(50_000, $may['consumption']['unaccountedInflow']);
        // Перевод виден только в разрезе по конвертам, и в сумме он ноль.
        self::assertSame(['trip' => 500_000, 'home' => -500_000], array_column($may['allocatedByEnvelope'], 'amount', 'envelopeId'));
        // Найденные деньги увеличили итог, но не доход.
        self::assertSame(50_000, $may['balanceChange']);
        self::assertSame(11_050_000, $may['closing']['total']['plan']);
        // Резерв вырос на найденные 500: прирост виден в «отложено».
        self::assertSame(50_000, $may['savedGrowth']);
    }

    public function testDashboardShowsBalancesByTypeAndSavingsOverTime(): void
    {
        $this->threeSheets();

        $dashboard = $this->getJson('/api/budget/dashboard')->assertOk()->json();

        self::assertSame('2027-06-15', $dashboard['today']);
        self::assertSame(
            [
                ['type' => 'current', 'cashPlan' => 950_000, 'cashExact' => 950_000, 'bankPlan' => 2_800_000, 'bankExact' => 2_804_050],
                ['type' => 'future', 'cashPlan' => 0, 'cashExact' => 0, 'bankPlan' => 0, 'bankExact' => 0],
                ['type' => 'reserve', 'cashPlan' => 700_000, 'cashExact' => 700_000, 'bankPlan' => 0, 'bankExact' => 0],
                ['type' => 'savings', 'cashPlan' => 0, 'cashExact' => 0, 'bankPlan' => 4_500_000, 'bankExact' => 4_500_000],
            ],
            $dashboard['byType'],
        );
        self::assertSame(
            [
                ['number' => 1, 'date' => '2027-04-01', 'type' => 'initial', 'saved' => ['plan' => 3_500_000, 'exact' => 3_500_000], 'total' => ['plan' => 4_900_000, 'exact' => 4_900_000]],
                ['number' => 2, 'date' => '2027-04-10', 'type' => 'full', 'saved' => ['plan' => 5_200_000, 'exact' => 5_200_000], 'total' => ['plan' => 11_000_000, 'exact' => 11_000_000]],
                ['number' => 3, 'date' => '2027-05-05', 'type' => 'revision', 'saved' => ['plan' => 5_200_000, 'exact' => 5_200_000], 'total' => ['plan' => 8_950_000, 'exact' => 8_954_050]],
            ],
            $dashboard['timeline'],
        );
        // Разрез по типам сходится с итогом бюджета на главной странице.
        $total = $this->budget()['total'];
        foreach (['cashPlan', 'cashExact', 'bankPlan', 'bankExact'] as $key) {
            self::assertSame($total[$key], array_sum(array_column($dashboard['byType'], $key)), $key);
        }
    }

    public function testReportsFollowTheChangedAndDeletedLastSheet(): void
    {
        $this->threeSheets();
        self::assertSame(2_100_000, $this->digest('month', 2027, 5)['consumption']['plan']);

        // C14: в последнем листе исправлен остаток дома — 9 000 на 12 000. Потрачено на 3 000 меньше.
        $this->putJson('/api/budget/documents/3', [
            'form' => $this->mayRevision('12000'),
            'stateVersion' => $this->version(),
            'requestKey' => (string) Str::uuid(),
        ])->assertOk();
        $may = $this->digest('month', 2027, 5);
        self::assertSame(1_800_000, $may['consumption']['plan']);
        self::assertSame(9_250_000, $may['closing']['total']['plan']);
        self::assertSame(9_250_000, $this->getJson('/api/budget/dashboard')->json('timeline.2.total.plan'));

        // Лист удалён: мая в отчётах больше нет, апрель не изменился.
        $this->deleteJson('/api/budget/documents/3', [
            'stateVersion' => $this->version(),
            'requestKey' => (string) Str::uuid(),
        ])->assertOk();
        $may = $this->digest('month', 2027, 5);
        self::assertSame([], $may['documents']);
        self::assertFalse($may['consumption']['known']);
        self::assertSame(2, $may['closing']['number']);
        self::assertSame(11_000_000, $this->digest('all')['closing']['total']['plan']);
        self::assertCount(2, $this->getJson('/api/budget/dashboard')->json('timeline'));
    }

    public function testDigestUsesCurrentNamesAndKeepsArchivedEnvelopes(): void
    {
        $this->threeSheets();
        // Отпуск пуст: его можно убрать в архив. Дом переименован.
        $this->putJson('/api/budget/tree', [
            'stateVersion' => $this->version(),
            'mainEnvelopeId' => 'main',
            'nodes' => [
                self::envelope('main', 'Продукты'),
                self::group('goals', 'Большие цели'),
                self::envelope('trip', 'Отпуск', 'future', 'goals', archived: true),
                self::envelope('savings', 'Накопления', 'savings', 'goals'),
                self::envelope('reserve', 'Резерв', 'reserve'),
                self::envelope('home', 'Квартира'),
            ],
        ])->assertOk();

        $april = $this->digest('month', 2027, 4);

        $byId = array_column($april['allocatedByEnvelope'], null, 'envelopeId');
        self::assertSame('Квартира', $byId['home']['name']);
        self::assertSame(['Большие цели'], $byId['savings']['path']);
        // Числа от переименования не зависят.
        self::assertSame(6_500_000, $april['allocated']);
        // А сам лист хранит прежнее название.
        $names = array_column($this->getJson('/api/budget/documents/2')->assertOk()->json('tree'), 'name', 'id');
        self::assertSame('Дом', $names['home']);
    }

    public function testTodayFollowsTheTimezoneOfTheBudget(): void
    {
        // 22:30 по Гринвичу — в Омске уже следующие сутки.
        $this->travelTo('2027-06-15 22:30:00');
        $this->owner();
        $this->putJson('/api/budget/settings', [
            'stateVersion' => $this->version(),
            'timezone' => 'Asia/Omsk',
            'atmDenominations' => [5000, 1000],
        ])->assertOk();

        self::assertSame('2027-06-16', $this->digest('all')['today']);
        self::assertSame('2027-06-16', $this->getJson('/api/budget/dashboard')->assertOk()->json('today'));
    }

    public function testOnlyTheFourPeriodsAreAccepted(): void
    {
        $this->threeSheets();

        foreach ([
            '',
            'kind=week&year=2027&index=1',
            'kind=month&year=2027',
            'kind=month&year=2027&index=13',
            'kind=month&year=2027&index=0',
            'kind=quarter&year=2027&index=5',
            'kind=quarter&year=2027',
            'kind=year',
            'kind=year&year=1999',
            'kind=month&year=abc&index=1',
            'kind=month&year=2027&index=1.5',
        ] as $query) {
            $this->getJson('/api/budget/digest?' . $query)->assertStatus(422);
        }

        // Произвольного периода нет: посторонние границы ничего не меняют.
        $plain = $this->digest('month', 2027, 5);
        $forced = $this->getJson('/api/budget/digest?kind=month&year=2027&index=5&from=2027-04-01&to=2027-12-31')->assertOk()->json();
        self::assertSame($plain, $forced);
        // Для года номер месяца не нужен и не учитывается.
        self::assertSame($this->digest('year', 2027), $this->getJson('/api/budget/digest?kind=year&year=2027&index=77')->assertOk()->json());
    }

    public function testReportsOnlyReadAndAreNotCached(): void
    {
        $this->threeSheets();
        $version = $this->version();
        $row = DB::table('budgets')->first();
        $documents = DB::table('documents')->orderBy('number')->get()->all();
        file_put_contents($this->logFile(), '');

        $this->getJson('/api/budget/dashboard')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/budget/digest?kind=all')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->digest('month', 2027, 5);

        self::assertSame($version, $this->version());
        self::assertEquals($row, DB::table('budgets')->first());
        self::assertEquals($documents, DB::table('documents')->orderBy('number')->get()->all());
        self::assertSame('', (string) file_get_contents($this->logFile()));
    }

    public function testSecondOwnerSeesOnlyTheirOwnReports(): void
    {
        $this->threeSheets();
        $mine = $this->digest('all');

        $other = $this->browser('other');
        $other->verified('other@example.test');
        $other->login('other@example.test')->assertOk();

        $theirs = $other->getJson('/api/budget/digest?kind=all')->assertOk()->json();
        self::assertNull($theirs['range']);
        self::assertSame([], $theirs['documents']);
        self::assertSame(0, $theirs['income']);
        self::assertSame([], $theirs['sources']);
        self::assertSame([], $theirs['purposes']);
        self::assertSame([], $theirs['allocatedByEnvelope']);
        self::assertNull($theirs['closing']);
        $dashboard = $other->getJson('/api/budget/dashboard')->assertOk()->json();
        self::assertSame([], $dashboard['timeline']);
        self::assertSame(0, array_sum(array_column($dashboard['byType'], 'bankPlan')));
        // Чужой идентификатор бюджета в запросе ничего не открывает.
        $budgetId = Budget::query()->where('user_id', User::query()->where('email', 'owner@example.test')->value('id'))->value('id');
        self::assertNotNull($budgetId);
        $forced = $other->getJson('/api/budget/digest?kind=all&budget=' . $budgetId . '&budget_id=' . $budgetId)->assertOk()->json();
        self::assertSame($theirs, $forced);

        // У первого владельца всё на месте.
        $this->browser('default');
        self::assertSame($mine, $this->digest('all'));
        self::assertSame(6_500_000, $mine['income']);
    }

    public function testReportsNeedTheKeyService(): void
    {
        $this->threeSheets();
        file_put_contents($this->logFile(), '');

        $this->breakKeyService();
        $this->getJson('/api/budget/dashboard')->assertStatus(503)->assertJsonPath('code', 'keys_unavailable');
        $failed = $this->getJson('/api/budget/digest?kind=all')->assertStatus(503);
        self::assertStringNotContainsString('Сейф', (string) $failed->getContent());
        $this->restoreKeyService();

        self::assertSame(6_500_000, $this->digest('all')['income']);
        $log = (string) file_get_contents($this->logFile());
        foreach (['Сейф', 'Поездка', 'Накопления', '28040'] as $marker) {
            self::assertStringNotContainsString($marker, $log);
        }
    }

    public function testMissingSheetIsNoticedByReports(): void
    {
        $this->threeSheets();

        // Строка последнего листа пропала из базы в обход приложения.
        DB::table('documents')->where('number', 3)->delete();

        $this->getJson('/api/budget/digest?kind=all')->assertStatus(500)->assertJsonPath('code', 'integrity');
        $this->getJson('/api/budget/dashboard')->assertStatus(500)->assertJsonPath('code', 'integrity');
    }
}

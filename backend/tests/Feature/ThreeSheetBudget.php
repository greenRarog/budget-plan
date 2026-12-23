<?php

namespace Tests\Feature;

/**
 * Вымышленный бюджет из трёх листов, посчитанный вручную. На нём проверяются отчёты и PDF.
 *
 * 01.04 начальные остатки: счёт 10 000, дом 4 000 наличными, накопления 30 000 в банке, резерв 5 000 наличными.
 * 10.04 раскладка 65 000: счёту 20 000, дому 25 000, накоплениям 15 000, резерву 5 000;
 *       в сейф 1 000 из дома и 3 000 из резерва.
 * 05.05 ревизия: на счёте 28 040,50, в доме 9 000; из сейфа вернулись 2 000 в дом, из дома 1 500 на поездку.
 *
 * Тест, который пользуется этим бюджетом, закрепляет «сегодня» на 15.06.2027.
 */
trait ThreeSheetBudget
{
    private function owner(string $email = 'owner@example.test'): void
    {
        $this->verified($email);
        $this->login($email)->assertOk();
        $this->today = $this->budget()['today'];
        $this->putJson('/api/budget/tree', [
            'stateVersion' => 1,
            'mainEnvelopeId' => 'main',
            'nodes' => [
                self::envelope('main', 'Продукты'),
                self::group('goals', 'Цели'),
                self::envelope('trip', 'Отпуск', 'future', 'goals'),
                self::envelope('savings', 'Накопления', 'savings', 'goals'),
                self::envelope('reserve', 'Резерв', 'reserve'),
                self::envelope('home', 'Дом'),
            ],
        ])->assertOk();
    }

    private function initial(): void
    {
        $this->commit($this->form('initial', [], [
            self::row('main', bank: '10000'),
            self::row('trip'),
            self::row('savings', bank: '30000'),
            self::row('reserve', cash: '5000'),
            self::row('home', cash: '4000'),
        ], '2027-04-01'))->assertStatus(201);
    }

    private function aprilSheet(): void
    {
        $toSafe = static fn (string $amount): array => ['place' => 'cash', 'kind' => 'storage', 'amount' => $amount, 'purpose' => 'Сейф'];
        $this->commit($this->form('full', [self::income('60000'), self::income('5000', 'cash', source: 'Подработка')], [
            self::row('main', '20000', '20000', bank: '70000'),
            self::row('trip'),
            self::row('savings', '15000', '15000'),
            self::row('reserve', '5000', withdrawals: [$toSafe('3000')]),
            self::row('home', '25000', withdrawals: [$toSafe('1000')]),
        ], '2027-04-10'))->assertStatus(201);
    }

    /** @return array<string, mixed> */
    private function mayRevision(string $homeCash = '9000'): array
    {
        return $this->form('revision', [
            ['source' => 'Сейф', 'amount' => '2000', 'place' => 'cash', 'kind' => 'storage_return', 'alreadyCredited' => true],
        ], [
            self::row('main', bank: '28040,50'),
            self::row('trip'),
            self::row('savings'),
            self::row('reserve'),
            self::row('home', '2000', cash: $homeCash, withdrawals: [
                ['place' => 'cash', 'kind' => 'target_expense', 'amount' => '1500', 'purpose' => 'Поездка'],
            ]),
        ], '2027-05-05');
    }

    private function threeSheets(): void
    {
        $this->owner();
        $this->initial();
        $this->aprilSheet();
        $this->commit($this->mayRevision())->assertStatus(201);
    }

    /** @return array<string, mixed> */
    private function digest(string $kind, ?int $year = null, ?int $index = null): array
    {
        $query = http_build_query(array_filter(['kind' => $kind, 'year' => $year, 'index' => $index], static fn ($v) => $v !== null));

        return $this->getJson('/api/budget/digest?' . $query)->assertOk()->json();
    }
}

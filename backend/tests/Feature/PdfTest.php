<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\User;
use App\Pdf\PdfRenderer;
use App\Pdf\PdfService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * PDF листа, отчёта и пустого бланка (R11). Текст достаётся из готового файла и сверяется
 * с ручным расчётом на вымышленном бюджете — тем же, по которому проверяются отчёты.
 */
final class PdfTest extends TestCase
{
    use BuildsBudget;
    use ThreeSheetBudget;

    private const string SHEET_HEAD = 'Конверт Остаток наличными Остаток в банке Плюс Сумма Перенос в банк Итого наличными Итого в банке';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-06-15 12:00:00');
    }

    private function pdf(string $url): TestResponse
    {
        $response = $this->get($url);
        $response->assertOk();
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $response->getContent());
        self::assertSame((string) strlen((string) $response->getContent()), $response->headers->get('Content-Length'));

        return $response;
    }

    /** Любые пробелы и переносы строк сведены к одному пробелу. */
    private static function flat(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00a0}]+/u', ' ', $text));
    }

    /** @return list<string> текст страниц */
    private static function pages(string $pdf): array
    {
        return array_values(array_map(
            static fn ($page): string => self::flat($page->getText()),
            (new Parser())->parseContent($pdf)->getPages(),
        ));
    }

    /**
     * Текст файла без подписей внизу страниц. Заодно проверяет сами подписи: «… · стр. 2 из 3».
     */
    private function text(string $url, string $footer): string
    {
        $pages = self::pages((string) $this->pdf($url)->getContent());
        $body = [];
        foreach ($pages as $index => $page) {
            $mark = $footer . ' · стр. ' . ($index + 1) . ' из ' . count($pages);
            self::assertStringEndsWith($mark, $page);
            $body[] = trim(substr($page, 0, -strlen($mark)));
        }

        return implode(' ', $body);
    }

    /** Части текста идут в заданном порядке. */
    private static function assertInOrder(array $parts, string $text): void
    {
        $from = 0;
        foreach ($parts as $part) {
            $at = strpos($text, $part, $from);
            self::assertNotFalse($at, "нет «{$part}» после позиции $from в: $text");
            $from = $at + strlen($part);
        }
    }

    public function testFullSheetPdfMatchesTheHandCalculation(): void
    {
        $this->threeSheets();

        $response = $this->pdf('/api/budget/documents/2/pdf');
        self::assertSame('attachment; filename="list-2-2027-04-10.pdf"', $response->headers->get('Content-Disposition'));
        $text = $this->text('/api/budget/documents/2/pdf', 'Лист № 2 от 10.04.2027');

        self::assertInOrder([
            'Лист № 2. Полная раскладка от 10.04.2027',
            'Записан 15.06.2027 в 15:00, время Europe/Moscow.',
            'Поступления',
            'Работа — 60 000 ₽, на карту',
            'Подработка — 5 000 ₽, наличными',
            self::SHEET_HEAD,
            // Остаток наличными, в банке, плюс, сумма, перенос в банк, итого наличными, итого в банке.
            'Продукты основной 0 10 000 20 000 20 000 20 000 0 30 000',
            'Цели',
            'Отпуск 0 0 0 0 0',
            'Накопления 0 30 000 15 000 15 000 15 000 0 45 000',
            'Резерв 5 000 0 5 000 10 000 7 000 0',
            'Дом 4 000 0 25 000 29 000 28 000 0',
            'Изъятия',
            '«Резерв», наличные: 3 000 ₽ — Сейф (на хранение)',
            '«Дом», наличные: 1 000 ₽ — Сейф (на хранение)',
            'Итоги',
            'Поступило 65 000 ₽',
            'Разложено 65 000 ₽',
            'Сверено мест 10',
            'Изъято на хранение 4 000 ₽, на целевой расход 0 ₽',
            'Что сделать руками',
            'Снять в банкомате 25 000 ₽ — купюры: 5 000 × 5',
            'Перевести с основного счёта на счёт «Накопления» 15 000 ₽',
            'Положить в конверт «Резерв» 5 000 ₽ — купюры: 5 000 × 1',
            'Положить в конверт «Дом» 25 000 ₽ — купюры: 5 000 × 5 (из банкомата: 5 000 × 5)',
            'Вынуть из конверта «Резерв» 3 000 ₽ — Сейф (на хранение)',
            'Вынуть из конверта «Дом» 1 000 ₽ — Сейф (на хранение)',
            'На основном счёте должно остаться 30 000 ₽',
            'Поступление 2: купюры наличного поступления не названы: принят набор от крупных к мелким.',
        ], $text);
        // Этот лист уже не последний: пометки о возможном изменении на нём нет.
        self::assertStringNotContainsString('последний лист', $text);
    }

    public function testRevisionPdfShowsExactAmountsAndWhatWasCounted(): void
    {
        $this->threeSheets();

        $text = $this->text('/api/budget/documents/3/pdf', 'Лист № 3 от 05.05.2027');

        self::assertInOrder([
            'Лист № 3. Ревизия от 05.05.2027',
            'Это последний лист: его ещё можно изменить',
            'Сейф — 2 000 ₽, наличными, возврат из хранения',
            self::SHEET_HEAD,
            // Округлённая сумма не прячет точную: на счёте 28 200,50, по учёту было 30 000.
            'Продукты основной 0 28 000 точно 28 200,50 по учёту 30 000 0 0 28 000 точно 28 200,50',
            'Цели',
            'Отпуск 0 0 0 0 0',
            'Накопления 0 45 000 0 0 45 000',
            'Резерв 7 000 0 7 000 7 000 0',
            'Дом 9 000 по учёту 28 000 0 2 000 11 000 9 500 0',
            '«Дом», наличные: 1 500 ₽ — Поездка (целевой расход)',
            'Поступило 2 000 ₽, из них возврат из хранения 2 000 ₽',
            'Разложено 2 000 ₽',
            'Сверено мест 10',
            'Потрачено с прошлой сверки 21 000 ₽ (точно 20 799,50 ₽)',
            'Изъято на хранение 0 ₽, на целевой расход 1 500 ₽',
            'Положить в конверт «Дом» 2 000 ₽ — купюры: 2 000 × 1',
            'Вынуть из конверта «Дом» 1 500 ₽ — Поездка (целевой расход)',
            'На основном счёте должно остаться 28 000 ₽ (на деле 28 200,50 ₽)',
        ], $text);
    }

    public function testEveryKindOfSheetPrintsWithItsOwnColumns(): void
    {
        $this->threeSheets();
        $this->commit($this->form('quick', [self::income('6000', 'cash', source: 'Премия')], [
            ['envelopeId' => 'home', 'plus' => '6000', 'transfer' => '0'],
        ], '2027-05-20'))->assertStatus(201);

        $initial = $this->text('/api/budget/documents/1/pdf', 'Лист № 1 от 01.04.2027');
        self::assertInOrder([
            'Лист № 1. Начальная ревизия от 01.04.2027',
            'Конверт Остаток наличными Остаток в банке Итого наличными Итого в банке',
            'Продукты основной 0 10 000 по учёту 0 0 10 000',
            'Отпуск 0 0 0 0',
            'Накопления 0 30 000 по учёту 0 0 30 000',
            'Резерв 5 000 по учёту 0 0 5 000 0',
            'Дом 4 000 по учёту 0 0 4 000 0',
            'Начальные остатки 49 000 ₽',
            'Сверено мест 10',
            'На основном счёте должно остаться 10 000 ₽',
        ], $initial);
        self::assertStringNotContainsString('Плюс', $initial);
        self::assertStringNotContainsString('Поступления', $initial);

        self::assertStringContainsString('Лист № 2. Полная раскладка', $this->text('/api/budget/documents/2/pdf', 'Лист № 2 от 10.04.2027'));
        self::assertStringContainsString('Лист № 3. Ревизия', $this->text('/api/budget/documents/3/pdf', 'Лист № 3 от 05.05.2027'));

        $quick = $this->text('/api/budget/documents/4/pdf', 'Лист № 4 от 20.05.2027');
        self::assertInOrder([
            'Лист № 4. Быстрое пополнение от 20.05.2027',
            'Премия — 6 000 ₽, наличными',
            'Конверт Плюс Перенос в банк Итого наличными Итого в банке',
            'Дом 6 000 15 500 0',
            'Поступило 6 000 ₽',
            'Разложено 6 000 ₽',
            'Положить в конверт «Дом» 6 000 ₽',
        ], $quick);
        // Быстрое пополнение остатки не сверяет: ни столбцов остатков, ни строк других конвертов.
        self::assertStringNotContainsString('Остаток', $quick);
        self::assertStringNotContainsString('Сверено', $quick);
        self::assertStringNotContainsString('Резерв', $quick);

        $this->get('/api/budget/documents/5/pdf')->assertStatus(404);
        $this->get('/api/budget/documents/0/pdf')->assertStatus(404);
    }

    public function testPdfShowsFoundMoneyUncountedPlacesAndPendingReceipts(): void
    {
        $this->owner();
        $this->initial();
        $this->aprilSheet();
        // Ревизия: 5 000 переложены из дома в отпуск, в резерве нашлось на 500 больше, дом не пересчитывали.
        $this->commit($this->form('revision', [], [
            self::row('main'),
            self::row('trip', '5000'),
            self::row('savings'),
            self::row('reserve', cash: '7500'),
            ['envelopeId' => 'home', 'cash' => ['status' => 'skipped'], 'bank' => ['status' => 'skipped'], 'plus' => '-5000', 'transfer' => '', 'withdrawals' => []],
        ], '2027-05-05'))->assertStatus(201);
        // Быстрое пополнение: зарплата ещё не пришла на карту.
        $this->commit($this->form('quick', [self::income('1 000', credited: false)], [
            ['envelopeId' => 'main', 'plus' => '1000', 'transfer' => '1000'],
        ], '2027-05-20'))->assertStatus(201);

        $revision = $this->text('/api/budget/documents/3/pdf', 'Лист № 3 от 05.05.2027');
        self::assertInOrder([
            'Продукты основной 0 30 000 0 0 30 000',
            'Отпуск 0 0 5 000 5 000 5 000 0',
            'Накопления 0 45 000 0 0 45 000',
            // В резерве насчитали 7 500 при 7 000 по учёту.
            'Резерв 7 500 по учёту 7 000 0 7 500 7 500 0',
            // Дом не пересчитывали: остаток взят из учёта и так и подписан.
            'Дом 28 000 не сверялся 0 не сверялся −5 000 23 000 23 000 0',
            'Поступило 0 ₽',
            'Разложено 0 ₽',
            'Сверено мест 8, не сверялось 2',
            'Неучтённый приход 500 ₽',
            'Достать из конверта «Дом» 5 000 ₽ — купюры: 5 000 × 1',
            'Положить в конверт «Отпуск» 5 000 ₽ — купюры: 5 000 × 1',
            'На основном счёте должно остаться 30 000 ₽',
            '«Дом»: купюры, которые вынимаются, не названы: принят набор от крупных к мелким.',
        ], $revision);
        self::assertStringNotContainsString('Потрачено с прошлой сверки', $revision);
        self::assertStringNotContainsString('Изъят', $revision);

        $may = $this->text('/api/budget/digest/pdf?kind=month&year=2027&index=5', 'Отчёт: Май 2027');
        self::assertInOrder([
            'Доход 1 000 ₽',
            'Выделено конвертам 1 000 ₽',
            // Расход известен и равен нулю: это не «нет данных».
            'Потрачено, оценка 0 ₽',
            'Отложено 500 ₽',
            'Работа доход 1 000',
            'Продукты текущие расходы 1 000',
            'Цели / Отпуск будущие расходы 5 000',
            'Дом текущие расходы −5 000',
            'Итого 1 000',
            'Сумма с минусом — деньги, которые забрали из конверта и отдали другим.',
            'Отрезок Потрачено Неучтённый приход',
            '10 апреля – 5 мая 2027 не пересчитано мест: 2 0 500',
            'Итого 0 500',
            'Неучтённый приход — денег оказалось больше, чем по учёту; в доход он не входит.',
            'Расход непересчитанных мест попадёт в следующий отрезок.',
            'Изъятий не было.',
            'Прирост накоплений и резерва +500 ₽',
            'В накоплениях и резерве было 52 000 ₽, стало 52 500 ₽.',
            'Было на начало 110 000 ₽',
            'Пришло +1 000 ₽',
            'Изъято 0 ₽',
            'Потрачено, оценка 0 ₽',
            'Неучтённый приход +500 ₽',
            'Стало на конец 111 500 ₽',
            '№ 3. Ревизия от 05.05.2027',
            '№ 4. Быстрое пополнение от 20.05.2027',
        ], $may);
        self::assertStringNotContainsString('нет данных', $may);
        self::assertStringNotContainsString('Возвраты из хранения', $may);

        $quick = $this->text('/api/budget/documents/4/pdf', 'Лист № 4 от 20.05.2027');
        self::assertInOrder([
            'Работа — 1 000 ₽, на карту, ещё не пришло',
            'Конверт Плюс Перенос в банк Итого наличными Итого в банке',
            'Продукты основной 1 000 1 000 0 31 000',
            'На основном счёте должно остаться 31 000 ₽',
        ], $quick);
    }

    public function testRowNoteIsPrintedUnderTheEnvelopeNameAndTooLongOneIsRefused(): void
    {
        $this->threeSheets();
        $rows = [
            ['envelopeId' => 'main', 'plus' => '1000', 'transfer' => '1000', 'note' => 'мастеру до пятницы'],
            ['envelopeId' => 'home', 'plus' => '500', 'transfer' => '', 'note' => ''],
        ];
        $form = $this->form('quick', [self::income('1 500')], $rows, '2027-06-01');

        $long = $form;
        $long['rows'][0]['note'] = str_repeat('я', 121);
        $this->commit($long)->assertStatus(422)->assertJsonPath('formErrors', [['path' => 'rows.0.note', 'code' => 'too_long']]);

        $this->commit($form)->assertStatus(201)->assertJsonPath('number', 4);
        $stored = $this->getJson('/api/budget/documents/4')->assertOk();
        $stored->assertJsonPath('document.rows.0.note', 'мастеру до пятницы')->assertJsonPath('form.rows.0.note', 'мастеру до пятницы');
        $stored->assertJsonPath('document.rows.1.note', '');

        $text = $this->text('/api/budget/documents/4/pdf', 'Лист № 4 от 01.06.2027');
        // Пометка стоит сразу под названием своего конверта, у строки без пометки ничего не добавлено.
        self::assertInOrder(['Продукты основной мастеру до пятницы 1 000', 'Дом 500'], $text);
        self::assertSame(1, substr_count($text, 'мастеру до пятницы'));
    }

    public function testOldSheetKeepsItsNamesAfterRename(): void
    {
        $this->threeSheets();
        $before = $this->text('/api/budget/documents/2/pdf', 'Лист № 2 от 10.04.2027');

        $budget = $this->budget();
        $renamed = ['home' => 'Квартира', 'goals' => 'Планы'];
        $nodes = array_map(static fn (array $node): array => [
            'id' => $node['id'], 'kind' => $node['kind'], 'name' => $renamed[$node['id']] ?? $node['name'],
            'parentId' => $node['parentId'], 'type' => $node['type'], 'archived' => $node['archived'],
        ], $budget['tree']);
        $this->putJson('/api/budget/tree', ['stateVersion' => $budget['stateVersion'], 'mainEnvelopeId' => 'main', 'nodes' => $nodes])->assertOk();

        // Старый лист печатается с названиями на день фиксации — слово в слово, как до переименования.
        $after = $this->text('/api/budget/documents/2/pdf', 'Лист № 2 от 10.04.2027');
        self::assertSame($before, $after);
        self::assertStringContainsString('Дом 4 000 0 25 000 29 000 28 000 0', $after);
        self::assertStringContainsString('Положить в конверт «Дом» 25 000 ₽', $after);
        self::assertStringNotContainsString('Квартира', $after);
        self::assertStringNotContainsString('Планы', $after);

        // Бланк и отчёт — с нынешними названиями.
        $blank = $this->text('/api/budget/blank/pdf', 'Пустой бланк');
        self::assertInOrder(['Продукты основной', 'Планы', 'Отпуск', 'Накопления', 'Резерв', 'Квартира'], $blank);
        self::assertStringNotContainsString('Дом', $blank);
        self::assertStringNotContainsString('Цели', $blank);
        $report = $this->text('/api/budget/digest/pdf?kind=all', 'Отчёт: Всё время');
        self::assertStringContainsString('Квартира текущие расходы 27 000', $report);
        self::assertStringContainsString('Планы / Накопления накопления 15 000', $report);
    }

    public function testPdfFollowsTheChangedLastSheet(): void
    {
        $this->threeSheets();
        $old = $this->text('/api/budget/documents/3/pdf', 'Лист № 3 от 05.05.2027');
        self::assertStringContainsString('Записан 15.06.2027 в 15:00', $old);

        // В доме оказалось 12 000, а не 9 000: лист исправляют через полчаса.
        $this->travel(30)->minutes();
        $this->putJson('/api/budget/documents/3', [
            'form' => $this->mayRevision('12000'), 'stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid(),
        ])->assertOk();

        $new = $this->text('/api/budget/documents/3/pdf', 'Лист № 3 от 05.05.2027');
        self::assertStringContainsString('Записан 15.06.2027 в 15:30', $new);
        self::assertStringContainsString('Дом 12 000 по учёту 28 000 0 2 000 14 000 12 500 0', $new);
        self::assertStringContainsString('Потрачено с прошлой сверки 18 000 ₽ (точно 17 799,50 ₽)', $new);
        self::assertStringNotContainsString('9 500', $new);
        self::assertStringNotContainsString('21 000', $new);

        $may = $this->text('/api/budget/digest/pdf?kind=month&year=2027&index=5', 'Отчёт: Май 2027');
        self::assertStringContainsString('10 апреля – 5 мая 2027 18 000 точно 17 799,50', $may);
        self::assertStringContainsString('Стало на конец 92 500 ₽ точно 92 700,50 ₽', $may);
        self::assertStringNotContainsString('21 000', $may);

        // Удалённый лист не печатается, отчёт возвращается к двум листам.
        $this->deleteJson('/api/budget/documents/3', ['stateVersion' => $this->version(), 'requestKey' => (string) Str::uuid()])->assertOk();
        $this->get('/api/budget/documents/3/pdf')->assertStatus(404);
        $all = $this->text('/api/budget/digest/pdf?kind=all', 'Отчёт: Всё время');
        self::assertStringContainsString('Стало на конец 110 000 ₽', $all);
        self::assertStringNotContainsString('Поездка', $all);
    }

    public function testDigestPdfMatchesTheReportForAllFourPeriods(): void
    {
        $this->threeSheets();

        $april = $this->pdf('/api/budget/digest/pdf?kind=month&year=2027&index=4');
        self::assertSame('attachment; filename="otchet-2027-04.pdf"', $april->headers->get('Content-Disposition'));
        self::assertInOrder([
            'Отчёт: Апрель 2027',
            'Период: 01.04.2027 – 30.04.2027. Составлен 15.06.2027.',
            'Итоги',
            'Доход 65 000 ₽',
            'Выделено конвертам 65 000 ₽',
            'Потрачено, оценка 0 ₽',
            'Отложено 21 000 ₽',
            'Откуда пришло, ₽',
            'Работа доход 60 000',
            'Подработка доход 5 000',
            'Доход 65 000',
            'Выделено конвертам, ₽',
            'Продукты текущие расходы 20 000',
            'Цели / Накопления накопления 15 000',
            'Резерв резерв 5 000',
            'Дом текущие расходы 25 000',
            'Итого 65 000',
            'Потрачено, оценка, ₽',
            '1 апреля – 10 апреля 2027 0',
            'Итого 0',
            'Изъятия, ₽',
            'Сейф на хранение 4 000',
            'На хранение 4 000',
            'На целевые расходы 0',
            'Отложено',
            'Прирост накоплений и резерва +17 000 ₽',
            'Изъято на хранение +4 000 ₽',
            'Возвращено из хранения 0 ₽',
            'Отложено 21 000 ₽',
            'В накоплениях и резерве было 0 ₽, стало 52 000 ₽.',
            'Баланс периода',
            'Было на начало листов ещё не было',
            'Начальные остатки +49 000 ₽',
            'Пришло +65 000 ₽',
            'Изъято −4 000 ₽',
            'Потрачено, оценка 0 ₽',
            'Стало на конец 110 000 ₽',
            'Листы периода',
            '№ 1. Начальная ревизия от 01.04.2027',
            '№ 2. Полная раскладка от 10.04.2027',
        ], $this->text('/api/budget/digest/pdf?kind=month&year=2027&index=4', 'Отчёт: Апрель 2027'));

        $may = $this->text('/api/budget/digest/pdf?kind=month&year=2027&index=5', 'Отчёт: Май 2027');
        self::assertInOrder([
            'Доход 0 ₽',
            'Выделено конвертам 2 000 ₽ из них 2 000 ₽ вернулось из хранения',
            'Потрачено, оценка 21 000 ₽',
            'Отложено −2 000 ₽',
            'Сейф возврат из хранения 2 000',
            'Доход 0',
            'Возвраты из хранения, в доход не входят 2 000',
            'Дом текущие расходы 2 000',
            '10 апреля – 5 мая 2027 21 000 точно 20 799,50',
            'Итого 21 000 точно 20 799,50',
            'Поездка целевой расход 1 500',
            'На хранение 0',
            'На целевые расходы 1 500',
            'Возвращено из хранения −2 000 ₽',
            'Было на начало 110 000 ₽',
            'Пришло +2 000 ₽',
            'Изъято −1 500 ₽',
            'Потрачено, оценка −21 000 ₽',
            'Стало на конец 89 500 ₽ точно 89 700,50 ₽',
            '№ 3. Ревизия от 05.05.2027',
        ], $may);
        self::assertStringNotContainsString('Начальные остатки +', $may);

        // Квартал, год и всё время на этом бюджете дают одни и те же суммы: апрель плюс май.
        $whole = [
            'Доход 65 000 ₽',
            'Выделено конвертам 67 000 ₽ из них 2 000 ₽ вернулось из хранения',
            'Потрачено, оценка 21 000 ₽',
            'Отложено 19 000 ₽',
            'Дом текущие расходы 27 000',
            'Итого 67 000',
            '1 апреля – 10 апреля 2027 0',
            '10 апреля – 5 мая 2027 21 000 точно 20 799,50',
            'Сейф на хранение 4 000',
            'Поездка целевой расход 1 500',
            'Начальные остатки +49 000 ₽',
            'Пришло +67 000 ₽',
            'Изъято −5 500 ₽',
            'Потрачено, оценка −21 000 ₽',
            'Стало на конец 89 500 ₽ точно 89 700,50 ₽',
            '№ 1. Начальная ревизия от 01.04.2027',
            '№ 3. Ревизия от 05.05.2027',
        ];
        $quarter = $this->pdf('/api/budget/digest/pdf?kind=quarter&year=2027&index=2');
        self::assertSame('attachment; filename="otchet-2027-kv2.pdf"', $quarter->headers->get('Content-Disposition'));
        $text = $this->text('/api/budget/digest/pdf?kind=quarter&year=2027&index=2', 'Отчёт: 2 квартал 2027');
        self::assertInOrder(['Отчёт: 2 квартал 2027', 'Период: 01.04.2027 – 30.06.2027.', ...$whole], $text);

        $year = $this->pdf('/api/budget/digest/pdf?kind=year&year=2027');
        self::assertSame('attachment; filename="otchet-2027.pdf"', $year->headers->get('Content-Disposition'));
        $text = $this->text('/api/budget/digest/pdf?kind=year&year=2027', 'Отчёт: 2027 год');
        self::assertInOrder(['Отчёт: 2027 год', 'Период: 01.01.2027 – 31.12.2027.', ...$whole], $text);

        $all = $this->pdf('/api/budget/digest/pdf?kind=all');
        self::assertSame('attachment; filename="otchet-vse-vremya.pdf"', $all->headers->get('Content-Disposition'));
        $text = $this->text('/api/budget/digest/pdf?kind=all', 'Отчёт: Всё время');
        self::assertInOrder(['Отчёт: Всё время', 'С первого листа 01.04.2027 по последний 05.05.2027.', ...$whole], $text);
    }

    public function testDigestPdfSaysNoDataInsteadOfZero(): void
    {
        $this->owner();
        $this->initial();

        // Одна сверка: расход оценить не из чего. Это «нет данных», а не 0 ₽.
        $april = $this->text('/api/budget/digest/pdf?kind=month&year=2027&index=4', 'Отчёт: Апрель 2027');
        self::assertInOrder([
            'Потрачено, оценка нет данных',
            'Поступлений не было.',
            'Конверты не пополнялись.',
            'Недостаточно данных. Расход считается между двумя пересчётами остатков',
            'Изъятий не было.',
            'Потрачено, оценка нет данных',
            'Стало на конец 49 000 ₽',
        ], $april);
        self::assertStringNotContainsString('Потрачено, оценка 0 ₽', $april);

        // Период без листов.
        $march = $this->text('/api/budget/digest/pdf?kind=month&year=2027&index=3', 'Отчёт: Март 2027');
        self::assertInOrder(['Потрачено, оценка нет данных', 'Было на начало листов ещё не было', 'Стало на конец листов ещё не было', 'В этом периоде листов нет.'], $march);
    }

    public function testBudgetWithoutSheetsStillPrintsAReportAndABlank(): void
    {
        $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();

        $report = $this->text('/api/budget/digest/pdf?kind=all', 'Отчёт: Всё время');
        self::assertStringContainsString('Листов пока нет. Отчёт появится после первого листа.', $report);
        // Конвертов ещё нет: в бланке только запасные строки.
        $blank = $this->text('/api/budget/blank/pdf', 'Пустой бланк');
        self::assertStringContainsString(self::SHEET_HEAD, $blank);
        $this->get('/api/budget/documents/1/pdf')->assertStatus(404);
    }

    public function testDigestPdfAcceptsOnlyTheFourPeriods(): void
    {
        $this->threeSheets();

        foreach ([
            '', 'kind=week&year=2027&index=1', 'kind=month&year=2027', 'kind=month&year=2027&index=13',
            'kind=quarter&year=2027&index=5', 'kind=year', 'kind=year&year=1999', 'from=2027-04-01&to=2027-04-15',
        ] as $query) {
            $response = $this->get('/api/budget/digest/pdf?' . $query);
            $response->assertStatus(422);
            self::assertStringNotContainsString('%PDF', (string) $response->getContent(), $query);
        }
    }

    public function testBlankFormHasCurrentEnvelopesAndSpareRows(): void
    {
        $this->threeSheets();
        // «Отпуск» пуст и убран в архив; у новой группы нет действующих конвертов.
        $budget = $this->budget();
        $nodes = array_map(static fn (array $node): array => [
            'id' => $node['id'], 'kind' => $node['kind'], 'name' => $node['name'],
            'parentId' => $node['parentId'], 'type' => $node['type'], 'archived' => $node['id'] === 'trip' ? true : $node['archived'],
        ], $budget['tree']);
        $nodes[] = self::group('empty', 'Пустая группа');
        $nodes[] = self::envelope('gift', 'Подарки', 'future');
        $this->putJson('/api/budget/tree', ['stateVersion' => $budget['stateVersion'], 'mainEnvelopeId' => 'main', 'nodes' => $nodes])->assertOk();

        $response = $this->pdf('/api/budget/blank/pdf');
        self::assertSame('attachment; filename="blank.pdf"', $response->headers->get('Content-Disposition'));
        $blank = $this->text('/api/budget/blank/pdf', 'Пустой бланк');

        self::assertInOrder([
            'Лист бюджета',
            'Дата:',
            'Поступления (откуда, сколько, наличными или на карту):',
            self::SHEET_HEAD,
            'Продукты основной',
            'Цели',
            'Накопления',
            'Резерв',
            'Дом',
            'Подарки',
            'Изъятия (из какого конверта, сколько, на что):',
        ], $blank);
        self::assertStringNotContainsString('Отпуск', $blank);
        self::assertStringNotContainsString('Пустая группа', $blank);
        // Бланк пустой: сумм бюджета в нём нет.
        self::assertDoesNotMatchRegularExpression('/\d{2}/', $blank);

        // Запасные строки для статей, вписанных от руки.
        self::assertGreaterThanOrEqual(3, PdfService::SPARE_ROWS);
        $html = view('pdf.blank', ['lines' => [], 'spare' => PdfService::SPARE_ROWS])->render();
        self::assertSame(PdfService::SPARE_ROWS, substr_count($html, '<tr class="spare">'));
        self::assertSame(PdfService::SPARE_ROWS * 8, substr_count($html, 'class="write"'));
    }

    public function testLongNamesAndLongSheetsBreakAcrossPagesWithoutLoss(): void
    {
        $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $this->today = $this->budget()['today'];

        $nodes = [];
        $rows = [];
        $names = [];
        for ($i = 1; $i <= 70; $i++) {
            if ($i % 25 === 1) {
                $nodes[] = self::group('g' . $i, 'Группа с длинным названием № ' . $i . ' ' . str_repeat('и ещё слово ', 4));
            }
            // Название в 80 знаков — предел. У каждого третьего в хвосте нет пробелов.
            $tail = $i % 3 === 0 ? str_repeat('оченьдлинноеназваниебезпробелов', 4) : str_repeat('длинное название из многих слов ', 4);
            $name = mb_substr(sprintf('Конверт %03d %s', $i, $tail), 0, 80);
            $names[] = trim($name);
            $group = 'g' . (intdiv($i - 1, 25) * 25 + 1);
            $nodes[] = self::envelope('e' . $i, $name, 'current', $group);
            $rows[] = self::row('e' . $i, bank: (1000 + $i) . ',37');
        }
        $this->putJson('/api/budget/tree', ['stateVersion' => 1, 'mainEnvelopeId' => 'e1', 'nodes' => $nodes])->assertOk();
        $this->commit($this->form('initial', [], $rows, '2027-04-01'))->assertStatus(201);

        foreach ([['/api/budget/documents/1/pdf', 'Лист № 1 от 01.04.2027', true], ['/api/budget/blank/pdf', 'Пустой бланк', false]] as [$url, $footer, $withAmounts]) {
            $pdf = (string) $this->pdf($url)->getContent();
            $parsed = (new Parser())->parseContent($pdf);
            $pages = $parsed->getPages();
            self::assertGreaterThanOrEqual(3, count($pages), $url);

            $raw = '';
            foreach ($pages as $index => $page) {
                $flat = self::flat($page->getText());
                // Шапка таблицы повторяется на каждой странице, где есть строки листа.
                if (str_contains($flat, 'Конверт 0')) {
                    self::assertStringContainsString($withAmounts ? 'Конверт Остаток наличными Остаток в банке Итого наличными Итого в банке' : self::SHEET_HEAD, $flat, "$url, страница " . ($index + 1));
                }
                self::assertStringEndsWith($footer . ' · стр. ' . ($index + 1) . ' из ' . count($pages), $flat);
                $raw .= "\n" . $page->getText();
                // Ни одна надпись не начинается за полями листа A4, положенного набок.
                foreach ($page->getDataTm() as $item) {
                    [$x, $y] = [(float) $item[0][4], (float) $item[0][5]];
                    self::assertGreaterThan(30, $x, "$url: текст «{$item[1]}» левее поля");
                    self::assertLessThan(841.89 - 30, $x, "$url: текст «{$item[1]}» правее поля");
                    self::assertGreaterThan(20, $y);
                    self::assertLessThan(595.28 - 30, $y);
                }
            }
            // Каждое название напечатано ровно один раз и целиком, каждая сумма на месте.
            $solid = (string) preg_replace('/[\s\x{00a0}]+/u', '', $raw);
            foreach ($names as $index => $name) {
                $needle = str_replace(' ', '', $name);
                self::assertSame(1, substr_count($solid, $needle), "$url: «{$name}»");
                if ($withAmounts) {
                    // Остаток в банке и итог в банке: по плану 1 000, точно 1 0NN,37.
                    self::assertSame(2, substr_count($solid, 'точно' . str_replace(' ', '', number_format(1001 + $index, 0, '', ' ')) . ',37'), $name);
                }
            }
            // Длинное название перенесено на новую строку, а не вылезло из своей ячейки.
            self::assertStringNotContainsString($names[2], $raw);
            self::assertStringNotContainsString(str_replace(' ', "\u{00a0}", $names[2]), $raw);
        }
    }

    public function testMarkupInNamesIsPrintedAsText(): void
    {
        $this->verified('owner@example.test');
        $this->login('owner@example.test')->assertOk();
        $this->today = $this->budget()['today'];
        $name = '<b>Жир</b> & <img src="file:///etc/passwd">';
        $this->putJson('/api/budget/tree', ['stateVersion' => 1, 'mainEnvelopeId' => 'main', 'nodes' => [
            self::envelope('main', $name),
            self::envelope('other', '{{ 7 * 7 }} @php echo 1; @endphp'),
        ]])->assertOk();
        $form = $this->form('initial', [], [self::row('main', bank: '1000'), self::row('other', cash: '500')], '2027-04-01');
        $form['note'] = '<script>alert(1)</script><style>*{display:none}</style>';
        $this->commit($form)->assertStatus(201);
        $this->commit($this->form('full', [self::income('2000', source: '<h1>Работа</h1>')], [
            self::row('main', '2000', '2000', bank: '3000', withdrawals: [
                ['place' => 'bank', 'kind' => 'target_expense', 'amount' => '500', 'purpose' => '</td></tr></table><p>Цель'],
            ]),
            self::row('other'),
        ], '2027-04-10'))->assertStatus(201);

        $first = $this->text('/api/budget/documents/1/pdf', 'Лист № 1 от 01.04.2027');
        self::assertStringContainsString('<script>alert(1)</script><style>*{display:none}</style>', $first);
        self::assertStringContainsString($name . ' основной 0 1 000', $first);
        self::assertStringContainsString('{{ 7 * 7 }} @php echo 1; @endphp 500', $first);
        self::assertStringNotContainsString('root:', $first);

        $second = $this->text('/api/budget/documents/2/pdf', 'Лист № 2 от 10.04.2027');
        self::assertStringContainsString('<h1>Работа</h1> — 2 000 ₽, на карту', $second);
        self::assertStringContainsString('</td></tr></table><p>Цель (целевой расход)', $second);
        // Таблица не развалилась: итоги и список действий на месте.
        self::assertInOrder(['Итоги', 'Поступило 2 000 ₽', 'Что сделать руками', 'На основном счёте должно остаться'], $second);

        $report = $this->text('/api/budget/digest/pdf?kind=all', 'Отчёт: Всё время');
        self::assertStringContainsString('<h1>Работа</h1> доход 2 000', $report);
        self::assertStringContainsString('</td></tr></table><p>Цель целевой расход 500', $report);
        self::assertStringContainsString($name, $this->text('/api/budget/blank/pdf', 'Пустой бланк'));
    }

    public function testOwnersGetOnlyTheirOwnPdfEvenWhenGeneratedInTurn(): void
    {
        $this->threeSheets();

        $this->browser('other')->verified('other@example.test');
        $this->login('other@example.test')->assertOk();
        $this->putJson('/api/budget/tree', ['stateVersion' => 1, 'mainEnvelopeId' => 'rent', 'nodes' => [
            self::envelope('rent', 'Аренда'), self::envelope('box', 'Копилка', 'savings'),
        ]])->assertOk();
        $this->commit($this->form('initial', [], [self::row('rent', bank: '77000'), self::row('box', cash: '3500')], '2027-04-02'))->assertStatus(201);

        // Адрес, подпись и примета своего файла у первого владельца, затем у второго.
        $urls = [
            ['/api/budget/documents/1/pdf', 'Лист № 1 от 01.04.2027', 'Продукты основной 0 10 000', 'Лист № 1 от 02.04.2027', 'Аренда основной 0 77 000'],
            ['/api/budget/digest/pdf?kind=all', 'Отчёт: Всё время', 'Стало на конец 89 500 ₽', 'Отчёт: Всё время', 'Стало на конец 80 500 ₽'],
            ['/api/budget/blank/pdf', 'Пустой бланк', 'Продукты основной', 'Пустой бланк', 'Аренда основной'],
        ];
        // Файлы собираются по очереди, дважды: в чужой файл ничего не просачивается и при повторе.
        for ($round = 0; $round < 2; $round++) {
            foreach ($urls as [$url, $mine, $myMark, $theirs, $theirMark]) {
                $first = $this->browser('default')->text($url, $mine);
                self::assertStringContainsString($myMark, $first);
                foreach (['Аренда', 'Копилка', '77 000', '80 500', '3 500'] as $foreign) {
                    self::assertStringNotContainsString($foreign, $first, $url);
                }

                $second = $this->browser('other')->text($url, $theirs);
                self::assertStringContainsString($theirMark, $second);
                foreach (['Продукты', 'Накопления', 'Резерв', 'Сейф', '28 200', '89 500', '49 000'] as $foreign) {
                    self::assertStringNotContainsString($foreign, $second, $url);
                }
            }
        }
        // У второго владельца один лист: чужие номера ему не открываются.
        $this->browser('other')->get('/api/budget/documents/2/pdf')->assertStatus(404);
        $this->browser('other')->get('/api/budget/documents/3/pdf')->assertStatus(404);

        // После выхода файл не отдаётся.
        $this->browser('default')->postJson('/api/logout')->assertOk();
        $response = $this->browser('default')->get('/api/budget/documents/1/pdf');
        $response->assertStatus(401);
        self::assertStringNotContainsString('%PDF', (string) $response->getContent());
    }

    public function testNothingIsLeftOnDiskInTheLogOrInFileProperties(): void
    {
        $this->threeSheets();
        $watched = [sys_get_temp_dir(), storage_path()];
        $before = self::files($watched);
        $rows = ['documents' => DB::table('documents')->count(), 'drafts' => DB::table('drafts')->count(), 'state' => $this->version()];
        @file_put_contents($this->logFile(), '');

        $files = [];
        foreach (['/api/budget/documents/3/pdf', '/api/budget/digest/pdf?kind=month&year=2027&index=5', '/api/budget/blank/pdf'] as $url) {
            $response = $this->pdf($url);
            $files[$url] = (string) $response->getContent();
            // Файл нельзя сохранять ни в браузере, ни на промежуточных узлах.
            self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        }

        // Новых файлов нет нигде, кроме заготовок страниц: в них разметка без данных.
        $new = array_diff(self::files($watched), $before);
        foreach ($new as $path) {
            self::assertStringStartsWith(storage_path('framework/views') . '/', $path);
        }
        self::assertSame([], glob(sys_get_temp_dir() . '/bp-pdf-*') ?: []);
        foreach (glob(storage_path('framework/views') . '/*.php') ?: [] as $compiled) {
            $code = (string) file_get_contents($compiled);
            foreach (['Продукты', 'Накопления', 'Поездка', 'Сейф', '28 200', 'example.test'] as $secret) {
                self::assertStringNotContainsString($secret, $code, $compiled);
            }
        }
        self::assertSame('', (string) file_get_contents($this->logFile()));
        // Сборка PDF только читает.
        self::assertSame($rows, ['documents' => DB::table('documents')->count(), 'drafts' => DB::table('drafts')->count(), 'state' => $this->version()]);

        // В свойствах и в самом файле нет почты и внутренних номеров владельца.
        $user = User::query()->sole();
        $budget = Budget::query()->sole();
        $titles = ['Лист бюджета', 'Отчёт по бюджету', 'Пустой бланк листа'];
        foreach (array_values($files) as $index => $pdf) {
            $details = (new Parser())->parseContent($pdf)->getDetails();
            self::assertSame($titles[$index], $details['Title']);
            self::assertSame([], array_intersect(array_keys($details), ['Author', 'Subject', 'Keywords', 'Creator']));
            foreach ([$user->email, 'example.test', (string) $user->id . '-', (string) $budget->id] as $secret) {
                self::assertStringNotContainsString($secret, $pdf);
                self::assertStringNotContainsString($secret, json_encode($details, JSON_UNESCAPED_UNICODE));
            }
        }

        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $this->json($method, '/api/budget/documents/3/pdf')->assertStatus(405);
        }
    }

    public function testTemporaryFolderIsRemovedEvenWhenBuildingFails(): void
    {
        $seen = null;
        try {
            PdfRenderer::withPrivateFolder(static function (string $folder) use (&$seen): never {
                $seen = $folder;
                file_put_contents($folder . '/part.tmp', 'служебный файл');
                throw new RuntimeException('сбой посреди сборки');
            });
            self::fail('ошибка должна дойти до вызывающего');
        } catch (RuntimeException $e) {
            self::assertSame('сбой посреди сборки', $e->getMessage());
        }
        self::assertIsString($seen);
        self::assertStringStartsWith(sys_get_temp_dir() . '/bp-pdf-', $seen);
        self::assertDirectoryDoesNotExist($seen);

        // Каталог закрыт для посторонних, пока существует.
        $mode = PdfRenderer::withPrivateFolder(static fn (string $folder): int => fileperms($folder) & 0777);
        self::assertSame(0700, $mode);
    }

    public function testTemporaryFolderIsRemovedWhenPhpRunsOutOfMemory(): void
    {
        // Отдельный процесс PHP с малым пределом памяти: сборка обрывается аварийно, мимо finally.
        $code = <<<'PHP'
            require $argv[1];
            \App\Pdf\PdfRenderer::withPrivateFolder(static function (string $folder): void {
                file_put_contents($folder . '/part.tmp', 'служебный файл');
                fwrite(STDOUT, $folder);
                $heap = [];
                while (true) {
                    $heap[] = str_repeat('x', 4096);
                }
            });
            PHP;
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=24M', '-d', 'display_errors=stderr', '-r', $code, '--', base_path('vendor/autoload.php')]);
        $process->run();

        self::assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('Allowed memory size', $process->getErrorOutput());
        $folder = $process->getOutput();
        self::assertStringStartsWith(sys_get_temp_dir() . '/bp-pdf-', $folder);
        self::assertDirectoryDoesNotExist($folder);
    }

    public function testFoldersLeftByKilledProcessesAreRemovedByTheNextPdf(): void
    {
        // Убитый процесс убрать за собой не может. Его каталог убирает следующая сборка,
        // а каталог сборки, идущей прямо сейчас у соседнего запроса, остаётся.
        $abandoned = sys_get_temp_dir() . '/bp-pdf-' . bin2hex(random_bytes(12));
        $running = sys_get_temp_dir() . '/bp-pdf-' . bin2hex(random_bytes(12));
        try {
            foreach ([$abandoned, $running] as $folder) {
                mkdir($folder, 0700);
                file_put_contents($folder . '/part.tmp', 'служебный файл');
            }
            touch($abandoned, time() - PdfRenderer::STALE_AFTER_SECONDS - 60);
            touch($running, time() - PdfRenderer::STALE_AFTER_SECONDS + 60);

            $this->owner();
            $this->pdf('/api/budget/blank/pdf');

            self::assertDirectoryDoesNotExist($abandoned);
            self::assertFileExists($running . '/part.tmp');
        } finally {
            foreach ([$abandoned, $running] as $folder) {
                @unlink($folder . '/part.tmp');
                @rmdir($folder);
            }
        }
        self::assertSame([], glob(sys_get_temp_dir() . '/bp-pdf-*') ?: []);
    }

    public function testPdfIsNotBuiltWhenKeyServiceIsDown(): void
    {
        $this->threeSheets();
        @file_put_contents($this->logFile(), '');
        $this->breakKeyService();

        foreach (['/api/budget/documents/3/pdf', '/api/budget/digest/pdf?kind=all', '/api/budget/blank/pdf'] as $url) {
            $response = $this->get($url);
            $response->assertStatus(503)->assertJsonPath('code', 'keys_unavailable');
            self::assertStringNotContainsString('%PDF', (string) $response->getContent());
        }
        $log = (string) file_get_contents($this->logFile());
        foreach (['Продукты', 'Накопления', '28 200', '28200'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
        $this->restoreKeyService();
        $this->pdf('/api/budget/blank/pdf');
    }

    public function testPdfRequestsAreLimitedPerOwner(): void
    {
        $this->owner();
        $this->browser('other')->verified('other@example.test');
        $this->login('other@example.test')->assertOk();

        $this->browser('default');
        for ($i = 0; $i < 20; $i++) {
            $this->get('/api/budget/blank/pdf')->assertOk();
        }
        $refused = $this->get('/api/budget/blank/pdf');
        $refused->assertStatus(429);
        self::assertStringNotContainsString('%PDF', (string) $refused->getContent());
        // Ограничение у каждого владельца своё.
        $this->browser('other')->get('/api/budget/blank/pdf')->assertOk();
    }

    /**
     * @param list<string> $roots
     * @return list<string>
     */
    private static function files(array $roots): array
    {
        $found = [];
        foreach ($roots as $root) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
                \RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            foreach ($iterator as $path => $info) {
                // Журнал проверяется отдельно: он обязан остаться пустым.
                if ($path !== storage_path('logs/laravel.log')) {
                    $found[] = (string) $path;
                }
            }
        }
        sort($found);

        return $found;
    }
}

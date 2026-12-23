<?php

namespace App\Pdf;

/**
 * Данные отчёта за период для печати. Берутся из того же расчёта, что и экран отчётов,
 * и подписаны теми же словами.
 */
final class DigestView
{
    /**
     * @param array<string, mixed> $digest ответ расчёта отчётов
     * @return array<string, mixed>
     */
    public static function build(array $digest): array
    {
        $period = $digest['period'];
        $consumption = $digest['consumption'];
        $known = (bool) $consumption['known'];
        $found = $consumption['unaccountedInflow'] > 0;
        $opening = $digest['opening'];
        $closing = $digest['closing'];

        $bounds = $period['from'] === null
            ? ($digest['range'] === null ? '' : 'С первого листа ' . Text::date($digest['range']['first']) . ' по последний ' . Text::date($digest['range']['last']) . '.')
            : 'Период: ' . Text::date($period['from']) . ' – ' . Text::date($period['to']) . '.';

        $allocation = [];
        foreach ($digest['allocatedByEnvelope'] as $row) {
            $allocation[] = [
                'path' => $row['path'] === [] ? '' : implode(' / ', $row['path']) . ' / ',
                'name' => $row['name'] ?? 'Удалённый конверт',
                'type' => $row['type'] === null ? '' : Text::ENVELOPE_TYPE[$row['type']],
                'amount' => Text::money($row['amount']),
            ];
        }

        $stretches = [];
        foreach ($consumption['stretches'] as $stretch) {
            $stretches[] = [
                'title' => Text::stretch($stretch['from'], $stretch['to']),
                'skipped' => (int) $stretch['skippedPlaces'],
                'spent' => Text::amount($stretch['plan'], $stretch['exact']),
                'found' => $stretch['unaccountedInflow'] === 0 && $stretch['unaccountedInflowExact'] === 0
                    ? '—'
                    : Text::amount($stretch['unaccountedInflow'], $stretch['unaccountedInflowExact']),
            ];
        }

        $balance = [['Было на начало', $opening === null ? 'листов ещё не было' : Text::rubles($opening['total']['plan'])]];
        if ($digest['initialBalance'] !== 0) {
            $balance[] = ['Начальные остатки', Text::signed($digest['initialBalance'])];
        }
        $balance[] = ['Пришло', Text::signed($digest['allocated'])];
        $balance[] = ['Изъято', Text::signed(-($digest['withdrawnToStorage'] + $digest['withdrawnToTarget']))];
        $balance[] = ['Потрачено, оценка', $known ? Text::signed(-$consumption['plan']) : 'нет данных'];
        if ($consumption['unaccountedInflow'] !== 0) {
            $balance[] = ['Неучтённый приход', Text::signed($consumption['unaccountedInflow'])];
        }
        $balance[] = ['Стало на конец', $closing === null
            ? 'листов ещё не было'
            : Text::rubles($closing['total']['plan'])
                . ($closing['total']['exact'] !== $closing['total']['plan'] ? ' точно ' . Text::rubles($closing['total']['exact']) : '')];

        return [
            'period' => Text::period($period['kind'], $period['year'], $period['index']),
            'bounds' => $bounds,
            'composed' => 'Составлен ' . Text::date($digest['today']) . '. Если последний лист изменят, отчёт станет другим.',
            'empty' => $digest['range'] === null,
            'tiles' => [
                ['Доход', Text::rubles($digest['income']), ''],
                ['Выделено конвертам', Text::rubles($digest['allocated']),
                    $digest['storageReturns'] > 0 ? 'из них ' . Text::rubles($digest['storageReturns']) . ' вернулось из хранения' : ''],
                ['Потрачено, оценка', $known ? Text::rubles($consumption['plan']) : 'нет данных', ''],
                ['Отложено', Text::rubles($digest['saved']), ''],
            ],
            'sources' => array_map(static fn (array $row): array => [
                'source' => $row['source'],
                'kind' => Text::RECEIPT[$row['kind']],
                'amount' => Text::money($row['amount']),
            ], $digest['sources']),
            'income' => Text::money($digest['income']),
            'storageReturns' => $digest['storageReturns'] > 0 ? Text::money($digest['storageReturns']) : null,
            'allocation' => $allocation,
            'allocated' => Text::money($digest['allocated']),
            'released' => array_any($digest['allocatedByEnvelope'], static fn (array $row): bool => $row['amount'] < 0),
            'known' => $known,
            'found' => $found,
            'stretches' => $stretches,
            'spent' => Text::amount($consumption['plan'], $consumption['exact']),
            'foundTotal' => Text::amount($consumption['unaccountedInflow'], $consumption['unaccountedInflowExact']),
            'skipped' => array_any($consumption['stretches'], static fn (array $stretch): bool => $stretch['skippedPlaces'] > 0),
            'purposes' => array_map(static fn (array $row): array => [
                'purpose' => $row['purpose'],
                'kind' => Text::WITHDRAWAL[$row['kind']],
                'amount' => Text::amount($row['plan'], $row['actual']),
            ], $digest['purposes']),
            'toStorage' => Text::money($digest['withdrawnToStorage']),
            'toTarget' => Text::money($digest['withdrawnToTarget']),
            'saved' => [
                ['Прирост накоплений и резерва', Text::signed($digest['savedGrowth'])],
                ['Изъято на хранение', Text::signed($digest['withdrawnToStorage'])],
                ['Возвращено из хранения', Text::signed(-$digest['storageReturns'])],
                ['Отложено', Text::rubles($digest['saved'])],
            ],
            'savedHint' => 'В накоплениях и резерве было ' . Text::rubles($opening['saved']['plan'] ?? 0)
                . ', стало ' . Text::rubles($closing['saved']['plan'] ?? 0) . '. Начальные остатки приростом не считаются.',
            'balance' => $balance,
            'sheets' => array_map(static fn (array $document): string => '№ ' . $document['number'] . '. '
                . Text::DOCUMENT[$document['type']] . ' от ' . Text::date($document['date']), $digest['documents']),
        ];
    }
}

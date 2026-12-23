<?php

namespace App\Pdf;

/**
 * Данные листа для печати. Повторяет то, что показывает страница листа:
 * те же строки, те же итоги и тот же список действий, с названиями на день фиксации.
 */
final class SheetView
{
    /**
     * @param array<string, mixed> $stored документ из истории, как его отдаёт сервер экрану
     * @return array<string, mixed>
     */
    public static function build(array $stored, string $timezone): array
    {
        $document = $stored['document'];
        $type = $document['type'];
        $balances = $type !== 'quick';
        $movement = $type !== 'initial';

        $names = array_column($stored['tree'], 'name', 'id');
        $parents = array_column($stored['tree'], 'parentId', 'id');
        $name = static fn (string $id): string => $names[$id] ?? 'конверт';
        $rows = array_column($document['rows'], null, 'envelopeId');

        // Группы показываются только те, в которых есть строки этого листа.
        $shown = [];
        foreach ($document['rows'] as $row) {
            for ($id = $row['envelopeId']; $id !== null && !isset($shown[$id]); $id = $parents[$id] ?? null) {
                $shown[$id] = true;
            }
        }

        $lines = [];
        foreach ($stored['tree'] as $node) {
            if (!isset($shown[$node['id']])) {
                continue;
            }
            $depth = 0;
            for ($id = $parents[$node['id']] ?? null; $id !== null && $depth < 50; $id = $parents[$id] ?? null) {
                $depth++;
            }
            $row = $rows[$node['id']] ?? null;
            if ($row === null) {
                $lines[] = ['group' => true, 'name' => $node['name'], 'depth' => $depth];

                continue;
            }
            $lines[] = [
                'group' => false,
                'name' => $node['name'],
                'depth' => $depth,
                'main' => (bool) $row['isMain'],
                'note' => (string) ($row['note'] ?? ''),
                'cashStart' => self::start($row['cash']),
                'bankStart' => self::start($row['bank']),
                'plus' => $row['plus'] === 0 ? '' : Text::money($row['plus']),
                'sum' => Text::money($row['sum']),
                'transfer' => $row['transfer'] === 0 ? null : self::pair($row['transfer'], $row['transferActual']),
                'cashEnd' => self::pair($row['cash']['endPlan'], $row['cash']['endExact']),
                'bankEnd' => self::pair($row['bank']['endPlan'], $row['bank']['endExact']),
            ];
        }

        $withdrawals = [];
        foreach ($document['rows'] as $row) {
            foreach ($row['withdrawals'] as $item) {
                $withdrawals[] = '«' . $name($row['envelopeId']) . '», ' . Text::PLACE[$item['place']] . ': ' . Text::rubles($item['plan'])
                    . ($item['actual'] !== $item['plan'] ? ' (на деле ' . Text::rubles($item['actual']) . ')' : '')
                    . ' — ' . $item['purpose'] . ' (' . Text::WITHDRAWAL[$item['kind']] . ')';
            }
        }

        $receipts = [];
        foreach ($document['receipts'] as $receipt) {
            $receipts[] = $receipt['source'] . ' — ' . Text::rubles($receipt['amount']) . ', '
                . ($receipt['place'] === 'cash' ? 'наличными' : 'на карту')
                . ($receipt['kind'] === 'storage_return' ? ', возврат из хранения' : '')
                . ($receipt['place'] === 'bank' && !$receipt['alreadyCredited'] ? ', ещё не пришло' : '');
        }

        return [
            'title' => 'Лист № ' . $stored['number'] . '. ' . Text::DOCUMENT[$type] . ' от ' . Text::date($document['date']),
            'recorded' => 'Записан ' . PdfService::moment($stored['committedAt'], $timezone) . ', время ' . $timezone . '.'
                . ($stored['isLast'] ? ' Это последний лист: его ещё можно изменить, тогда время записи станет другим.' : ''),
            'note' => (string) $document['note'],
            'receipts' => $receipts,
            'balances' => $balances,
            'movement' => $movement,
            'lines' => $lines,
            'withdrawals' => $withdrawals,
            'facts' => self::facts($document),
            'actions' => array_map(static fn (array $action): string => Text::action($action, $name), $stored['plan']['actions']),
            'remarks' => array_map(static fn (array $issue): string => Text::noteIssue($issue, $name), $stored['plan']['notes']['issues']),
        ];
    }

    /**
     * Остаток на начало: сумма и пометка, как на экране.
     *
     * @param array<string, mixed> $place
     * @return array{plan: string, exact: ?string, remark: ?string}
     */
    private static function start(array $place): array
    {
        $remark = null;
        if ($place['status'] === 'skipped') {
            $remark = 'не сверялся';
        } elseif ($place['status'] === 'entered' && $place['differencePlan'] !== 0) {
            $remark = 'по учёту ' . Text::money($place['accounted']['plan']);
        }

        return self::pair($place['startPlan'], $place['startExact']) + ['remark' => $remark];
    }

    /** @return array{plan: string, exact: ?string} */
    private static function pair(int $plan, int $exact): array
    {
        return ['plan' => Text::money($plan), 'exact' => $exact === $plan ? null : Text::money($exact)];
    }

    /**
     * Итоги листа. Строки с нулём не показываются.
     *
     * @param array<string, mixed> $document
     * @return list<array{0: string, 1: string}>
     */
    private static function facts(array $document): array
    {
        $totals = $document['totals'];
        $facts = [];
        if ($document['type'] !== 'initial') {
            $facts[] = ['Поступило', Text::rubles($totals['receipts'])
                . ($totals['storageReturns'] !== 0 ? ', из них возврат из хранения ' . Text::rubles($totals['storageReturns']) : '')];
            $facts[] = ['Разложено', Text::rubles($totals['distributed'])];
        } else {
            $facts[] = ['Начальные остатки', Text::rubles($totals['initialBalance'])];
        }
        if ($document['type'] !== 'quick') {
            $facts[] = ['Сверено мест', $totals['reconciledPlaces']
                . ($totals['skippedPlaces'] > 0 ? ', не сверялось ' . $totals['skippedPlaces'] : '')];
        }
        if ($totals['consumption'] !== 0) {
            $facts[] = ['Потрачено с прошлой сверки', Text::rubles($totals['consumption'])
                . ($totals['consumptionExact'] !== $totals['consumption'] ? ' (точно ' . Text::rubles($totals['consumptionExact']) . ')' : '')];
        }
        if ($totals['unaccountedInflow'] !== 0) {
            $facts[] = ['Неучтённый приход', Text::rubles($totals['unaccountedInflow'])];
        }
        if ($totals['withdrawnStoragePlan'] + $totals['withdrawnTargetPlan'] !== 0) {
            $facts[] = ['Изъято', 'на хранение ' . Text::rubles($totals['withdrawnStoragePlan'])
                . ', на целевой расход ' . Text::rubles($totals['withdrawnTargetPlan'])];
        }

        return $facts;
    }
}

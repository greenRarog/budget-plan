<?php

namespace App\Pdf;

/**
 * Данные листа для печати: те же суммы, что на странице листа, с названиями на день фиксации.
 *
 * Лист, в котором деньги двигаются, печатается двумя таблицами: что положить в конверты наличными
 * и что перевести на счета. Конверт попадает в таблицу, только если у него в этом месте что-то есть
 * или появляется; конверты без денег перечислены одной строкой под таблицами.
 * Начальная ревизия печатается одной таблицей остатков.
 */
final class SheetView
{
    /**
     * @param array<string, mixed> $stored документ из истории, как его отдаёт сервер экрану
     * @return array<string, mixed>
     */
    public static function build(array $stored): array
    {
        $document = $stored['document'];
        $type = $document['type'];
        $names = array_column($stored['tree'], 'name', 'id');
        $name = static fn (string $id): string => $names[$id] ?? 'конверт';

        if ($type === 'initial') {
            $tables = [self::balances($stored)];
        } else {
            // Быстрое пополнение остатки не сверяет: столбца «Было» в нём нет.
            $tables = [self::cash($stored, $type !== 'quick'), self::bank($stored, $type !== 'quick')];
        }

        $empty = [];
        foreach ($document['rows'] as $row) {
            if ($type !== 'initial' && self::cashChange($row) === null && self::bankChange($row) === null) {
                $note = (string) ($row['note'] ?? '');
                $empty[] = $name((string) $row['envelopeId']) . ($note === '' ? '' : ' (' . $note . ')');
            }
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
            'note' => (string) $document['note'],
            'receipts' => $receipts,
            'tables' => $tables,
            'empty' => $empty,
            'withdrawals' => $withdrawals,
            'facts' => self::facts($document),
            'actions' => Text::steps($stored['plan']['actions'], $name),
            'noActions' => Text::noSteps($stored['plan']['actions']),
            'remarks' => array_map(static fn (array $issue): string => Text::noteIssue($issue, $name), $stored['plan']['notes']['issues']),
        ];
    }

    /**
     * Начальная ревизия: движения нет, остатки обоих мест в одной таблице.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private static function balances(array $stored): array
    {
        return [
            'title' => 'Лист, ₽',
            'head' => [
                ['Конверт', 44, false],
                ['Остаток наличными', 14, true],
                ['Остаток в банке', 14, true],
                ['Итого наличными', 14, true],
                ['Итого в банке', 14, true],
            ],
            'lines' => self::lines($stored, static fn (array $row): array => [
                self::start($row['cash']),
                self::start($row['bank']),
                self::end($row['cash']),
                self::end($row['bank']),
            ]),
            'total' => null,
            'none' => '',
        ];
    }

    /**
     * Наличные: сколько положить в каждый конверт и какими купюрами.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private static function cash(array $stored, bool $balances): array
    {
        $notes = array_column($stored['plan']['notes']['rows'], null, 'envelopeId');
        $lines = self::lines($stored, static function (array $row) use ($balances, $notes): ?array {
            $change = self::cashChange($row);
            if ($change === null) {
                return null;
            }
            $own = $notes[$row['envelopeId']] ?? null;
            $pieces = match (true) {
                $own === null => '',
                $change < 0 => Text::notes($own['takeOut']),
                default => Text::notes(self::together($own['putInExisting'], $own['putInNew'])),
            };

            return [
                ...($balances ? [self::start($row['cash'])] : []),
                self::amount($change === 0 ? '' : Text::money($change), remark: $change < 0 ? 'забрать' : null),
                self::words($pieces),
                self::end($row['cash']),
            ];
        });

        $rows = $stored['document']['rows'];
        $sum = static fn (string $field): int => array_sum(array_map(static fn (array $row): int => $row['cash'][$field], $rows));
        $change = array_sum(array_map(static fn (array $row): int => $row['plus'] - $row['transfer'], $rows));

        return [
            'title' => 'Наличные: что положить в конверты, ₽',
            'head' => [
                ['Конверт', $balances ? 30 : 44, false],
                ...($balances ? [['Было', 14, true]] : []),
                ['Положить', 14, true],
                ['Купюрами', 28, false],
                ['Станет', 14, true],
            ],
            'lines' => $lines,
            'total' => self::several($lines) ? [
                ...($balances ? [self::pair($sum('startPlan'), $sum('startExact'))] : []),
                self::amount(Text::money($change)),
                self::words(''),
                // В быстром пополнении строк меньше, чем конвертов: их сумма не равна всем наличным.
                $balances ? self::pair($sum('endPlan'), $sum('endExact')) : self::words(''),
            ] : null,
            'none' => 'Наличных в этом листе нет.',
        ];
    }

    /**
     * Банк: сколько перевести с основного счёта на счёт каждого конверта. У основного счёта переводить нечего.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private static function bank(array $stored, bool $balances): array
    {
        $lines = self::lines($stored, static function (array $row) use ($balances): ?array {
            $change = self::bankChange($row);
            if ($change === null) {
                return null;
            }

            return [
                ...($balances ? [self::start($row['bank'])] : []),
                $change === 0
                    ? self::amount('')
                    : ['remark' => $change < 0 ? 'на основной счёт' : null] + self::pair($change, $row['transferActual']),
                self::end($row['bank']),
            ];
        });

        $rows = $stored['document']['rows'];
        $goals = array_values(array_filter($rows, static fn (array $row): bool => !$row['isMain']));
        $sum = static fn (string $field): int => array_sum(array_map(static fn (array $row): int => $row['bank'][$field], $rows));
        $moved = static fn (string $field): int => array_sum(array_column($goals, $field));

        return [
            'title' => 'Банк: что перевести на счета, ₽',
            'head' => [
                ['Конверт', $balances ? 46 : 64, false],
                ...($balances ? [['Было', 18, true]] : []),
                ['Перевести', 18, true],
                ['Станет', 18, true],
            ],
            'lines' => $lines,
            'total' => self::several($lines) ? [
                ...($balances ? [self::pair($sum('startPlan'), $sum('startExact'))] : []),
                self::pair($moved('transfer'), $moved('transferActual')),
                $balances ? self::pair($sum('endPlan'), $sum('endExact')) : self::words(''),
            ] : null,
            'none' => 'Денег на счетах в этом листе нет.',
        ];
    }

    /**
     * Сколько наличных кладётся в конверт по листу, без изъятий; ниже нуля — забрать.
     * Конверт, у которого наличных нет и не появляется, в таблицу наличных не попадает: null.
     *
     * @param array<string, mixed> $row
     */
    private static function cashChange(array $row): ?int
    {
        $change = $row['plus'] - $row['transfer'];

        return $change === 0 && self::untouched($row['cash']) ? null : $change;
    }

    /**
     * Сколько переводится на счёт конверта с основного счёта; ниже нуля — обратно на основной.
     * Основному счёту переводить нечего: что на нём остаётся, видно из «Станет».
     *
     * @param array<string, mixed> $row
     */
    private static function bankChange(array $row): ?int
    {
        $change = $row['isMain'] ? 0 : $row['transfer'];

        return $change === 0 && self::untouched($row['bank']) ? null : $change;
    }

    /** @param array<string, mixed> $place */
    private static function untouched(array $place): bool
    {
        return $place['startPlan'] === 0 && $place['startExact'] === 0 && $place['endPlan'] === 0
            && $place['endExact'] === 0 && $place['withdrawnPlan'] === 0;
    }

    /**
     * Строки таблицы в порядке дерева конвертов. Группы показываются только те, в которых есть строки этой таблицы.
     *
     * @param array<string, mixed> $stored
     * @param callable(array<string, mixed>): ?list<array<string, mixed>> $cells ячейки строки или null, если строки в таблице нет
     * @return list<array<string, mixed>>
     */
    private static function lines(array $stored, callable $cells): array
    {
        $parents = array_column($stored['tree'], 'parentId', 'id');
        $listed = [];
        $shown = [];
        foreach ($stored['document']['rows'] as $row) {
            $own = $cells($row);
            if ($own === null) {
                continue;
            }
            $listed[$row['envelopeId']] = [$row, $own];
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
            if (!isset($listed[$node['id']])) {
                $lines[] = ['group' => true, 'name' => $node['name'], 'depth' => $depth];

                continue;
            }
            [$row, $own] = $listed[$node['id']];
            $lines[] = [
                'group' => false,
                'name' => $node['name'],
                'depth' => $depth,
                'main' => (bool) $row['isMain'],
                'note' => (string) ($row['note'] ?? ''),
                'cells' => $own,
            ];
        }

        return $lines;
    }

    /**
     * Итог нужен, когда в таблице больше одной строки с суммами.
     *
     * @param list<array<string, mixed>> $lines
     */
    private static function several(array $lines): bool
    {
        return count(array_filter($lines, static fn (array $line): bool => !$line['group'])) > 1;
    }

    /**
     * Остаток на начало: сумма и пометка, как на экране.
     *
     * @param array<string, mixed> $place
     * @return array{plan: string, exact: ?string, remark: ?string, num: bool}
     */
    private static function start(array $place): array
    {
        $remark = null;
        if ($place['status'] === 'skipped') {
            $remark = 'не сверялся';
        } elseif ($place['status'] === 'entered' && $place['differencePlan'] !== 0) {
            $remark = 'по учёту ' . Text::money($place['accounted']['plan']);
        }

        return ['remark' => $remark] + self::pair($place['startPlan'], $place['startExact']);
    }

    /**
     * Остаток после листа. Изъятие подписано: без него «было» и «положить» не сходятся со «станет».
     *
     * @param array<string, mixed> $place
     * @return array{plan: string, exact: ?string, remark: ?string, num: bool}
     */
    private static function end(array $place): array
    {
        $remark = $place['withdrawnPlan'] === 0 ? null : 'изъято ' . Text::money($place['withdrawnPlan']);

        return ['remark' => $remark] + self::pair($place['endPlan'], $place['endExact']);
    }

    /** @return array{plan: string, exact: ?string, remark: ?string, num: bool} */
    private static function pair(int $plan, int $exact): array
    {
        return self::amount(Text::money($plan), $exact === $plan ? null : Text::money($exact));
    }

    /** @return array{plan: string, exact: ?string, remark: ?string, num: bool} */
    private static function amount(string $plan, ?string $exact = null, ?string $remark = null): array
    {
        return ['plan' => $plan, 'exact' => $exact, 'remark' => $remark, 'num' => true];
    }

    /**
     * Ячейка со словами, а не с суммой.
     *
     * @return array{plan: string, exact: ?string, remark: ?string, num: bool}
     */
    private static function words(string $text): array
    {
        return ['plan' => $text, 'exact' => null, 'remark' => null, 'num' => false];
    }

    /**
     * Два набора купюр вместе.
     *
     * @param array<int|string, int> $first
     * @param array<int|string, int> $second
     * @return array<int|string, int>
     */
    private static function together(array $first, array $second): array
    {
        foreach ($second as $value => $count) {
            $first[$value] = ($first[$value] ?? 0) + $count;
        }

        return $first;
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

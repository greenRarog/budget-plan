<?php

namespace Tests\Unit;

use App\Pdf\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Тексты PDF совпадают с текстами экрана: обе стороны проходят общую таблицу примеров
 * spec/print-text.json (в интерфейсе — frontend/lib/labels.test.ts). Все значения вымышлены.
 */
final class PdfTextTest extends TestCase
{
    private const string SPEC = __DIR__ . '/../../../spec/print-text.json';

    /** @return array<string, mixed> */
    private static function spec(): array
    {
        return json_decode((string) file_get_contents(self::SPEC), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function cases(): iterable
    {
        foreach (['money', 'amounts', 'dates', 'stretches', 'periods', 'notes', 'actions', 'noteIssues'] as $group) {
            foreach (self::spec()[$group] as $index => $case) {
                yield "$group #$index" => [$group, $case];
            }
        }
    }

    public function testTheTableIsNotEmpty(): void
    {
        $spec = self::spec();
        self::assertGreaterThan(10, count($spec['money']));
        self::assertGreaterThan(10, count($spec['actions']));
        self::assertGreaterThan(5, count($spec['noteIssues']));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function testTextMatchesTheSharedTable(string $group, array $case): void
    {
        $names = self::spec()['names'];
        $name = static fn (string $id): string => $names[$id] ?? 'конверт';
        switch ($group) {
            case 'money':
                self::assertSame($case['text'], Text::money($case['kopecks']));
                self::assertSame($case['rubles'], Text::rubles($case['kopecks']));
                self::assertSame($case['signed'], Text::signed($case['kopecks']));
                break;
            case 'amounts':
                self::assertSame($case['text'], Text::amount($case['plan'], $case['exact']));
                break;
            case 'dates':
                self::assertSame($case['text'], Text::date($case['iso']));
                self::assertSame($case['day'], Text::day($case['iso']));
                self::assertSame($case['dayWithYear'], Text::day($case['iso'], true));
                break;
            case 'stretches':
                self::assertSame($case['text'], Text::stretch($case['from'], $case['to']));
                break;
            case 'periods':
                self::assertSame($case['title'], Text::period($case['kind'], $case['year'], $case['index']));
                break;
            case 'notes':
                self::assertSame($case['text'], Text::notes($case['notes']));
                break;
            case 'actions':
                self::assertSame($case['text'], Text::action($case['action'], $name));
                break;
            case 'noteIssues':
                self::assertSame($case['text'], Text::noteIssue($case['issue'], $name));
                break;
        }
    }

    public function testDictionariesMatchTheSharedTable(): void
    {
        $labels = self::spec()['labels'];
        self::assertSame($labels['document'], Text::DOCUMENT);
        self::assertSame($labels['envelopeType'], Text::ENVELOPE_TYPE);
        self::assertSame($labels['place'], Text::PLACE);
        self::assertSame($labels['withdrawal'], Text::WITHDRAWAL);
        self::assertSame($labels['receipt'], Text::RECEIPT);
    }

    public function testOnlyStepsNotVisibleInTheSheetTableAreListed(): void
    {
        $steps = self::spec()['steps'];
        self::assertSame($steps['listed'], Text::LISTED_STEPS);
        self::assertSame($steps['nothing'], Text::NOTHING_BY_HAND);
        self::assertSame($steps['noAtm'], Text::NO_ATM);
        self::assertSame([], array_intersect($steps['hidden'], Text::LISTED_STEPS));

        $name = static fn (string $id): string => 'конверт';
        $step = static fn (string $kind): array => ['kind' => $kind, 'plan' => 100000, 'actual' => 100000, 'envelopeId' => 'e1'];
        self::assertGreaterThan(3, count($steps['lists']));
        foreach ($steps['lists'] as $case) {
            $actions = array_map($step, $case['kinds']);
            self::assertSame(
                array_map(static fn (string $kind): string => Text::action($step($kind), $name), $case['shown']),
                Text::steps($actions, $name),
            );
            if ($case['empty'] !== null) {
                self::assertSame($case['empty'], Text::noSteps($actions));
            }
        }
    }
}

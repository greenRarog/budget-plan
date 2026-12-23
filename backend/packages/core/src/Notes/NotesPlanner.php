<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Sheet\ComputedDocument;

/**
 * Подбор купюр для документа (R08, F13, F14).
 *
 * Цели по порядку: меньше вносить в банкомат, значит и меньше снимать; затем меньше купюр.
 * При равенстве крупные номиналы идут первыми, строки — в порядке листа.
 *
 * Имеющиеся купюры (вынутые из конвертов и пришедшие наличными) раскладываются
 * по конвертам, которым нужны наличные. Что не поместилось — вносится. Что осталось
 * добрать — снимается. Чистое снятие при этом равно рассчитанному по листу.
 *
 * Все суммы здесь — в шагах по 100 ₽, по самой мелкой купюре.
 */
final class NotesPlanner
{
    public static function plan(ComputedDocument $document, NotesInput $input): NotesPlan
    {
        $issues = [];
        $pool = Notes::none();
        $takeOut = [];
        $needs = [];
        $smallChange = false;

        foreach ($document->rows as $row) {
            // Изменение наличных строки без изъятий: изъятие выносится из конверта отдельным действием.
            $change = $row->plus->minus($row->transfer)->kopecks;
            $units = intdiv(abs($change), Denomination::UNIT_KOPECKS);
            $smallChange = $smallChange || abs($change) % Denomination::UNIT_KOPECKS !== 0;
            $given = $input->released[$row->envelopeId] ?? null;

            if ($change > 0) {
                $needs[$row->envelopeId] = $units;
            }
            if ($change >= 0 || $units === 0) {
                if ($given !== null && !$given->isEmpty()) {
                    $issues[] = new NotesIssue(NotesIssueCode::ReleasedNotesMismatch, $row->envelopeId);
                }
                continue;
            }

            if ($given === null) {
                $issues[] = new NotesIssue(NotesIssueCode::ReleasedNotesAssumed, $row->envelopeId);
            } elseif ($given->units() !== $units) {
                $issues[] = new NotesIssue(NotesIssueCode::ReleasedNotesMismatch, $row->envelopeId);
                $given = null;
            }
            $takeOut[$row->envelopeId] = $given ?? self::largestFirst($units);
            $pool = $pool->plus($takeOut[$row->envelopeId]);
        }

        foreach ($document->receipts as $index => $receipt) {
            if ($receipt->place !== Place::Cash) {
                continue;
            }
            $units = intdiv($receipt->amount->kopecks, Denomination::UNIT_KOPECKS);
            $smallChange = $smallChange || $receipt->amount->kopecks % Denomination::UNIT_KOPECKS !== 0;
            $given = $input->receiptNotes[$index] ?? null;
            if ($given === null) {
                $issues[] = new NotesIssue(NotesIssueCode::ReceiptNotesAssumed, receiptIndex: $index);
            } elseif ($given->units() !== $units) {
                $issues[] = new NotesIssue(NotesIssueCode::ReceiptNotesMismatch, receiptIndex: $index);
                $given = null;
            }
            $pool = $pool->plus($given ?? self::largestFirst($units));
        }
        if ($smallChange) {
            $issues[] = new NotesIssue(NotesIssueCode::SmallChange);
        }

        $placed = self::place($pool, $needs);

        // Чего не хватило из имеющихся купюр, добирается в банкомате.
        $atm = new ChangeTable($input->atmDenominations);
        $anyNote = new ChangeTable(Denomination::descending());
        $atmWithdraw = Notes::none();
        $exchangeReceive = Notes::none();
        $withdrawUnits = 0;
        $exchangeUnits = 0;
        $existingTotal = Notes::none();
        $putIn = [];
        foreach ($needs as $envelopeId => $units) {
            $existing = $placed[$envelopeId];
            $existingTotal = $existingTotal->plus($existing);
            $missing = $units - $existing->units();
            $withdrawUnits += $missing;

            $fromAtmUnits = $atm->reachableUpTo($missing);
            $new = $atm->exact($fromAtmUnits) ?? Notes::none();
            $atmWithdraw = $atmWithdraw->plus($new);
            if ($fromAtmUnits < $missing) {
                // Банкомат такими купюрами не выдаёт: остаток получается разменом.
                $changed = $anyNote->exact($missing - $fromAtmUnits) ?? Notes::none();
                $exchangeUnits += $missing - $fromAtmUnits;
                $exchangeReceive = $exchangeReceive->plus($changed);
                $new = $new->plus($changed);
            }
            $putIn[$envelopeId] = [$existing, $new];
        }

        $exchange = null;
        if ($exchangeUnits > 0) {
            $give = $atm->exact($exchangeUnits);
            $issues[] = new NotesIssue(NotesIssueCode::ExchangeNeeded);
            if ($give === null) {
                $issues[] = new NotesIssue(NotesIssueCode::AtmAmountUnavailable);
            } else {
                $atmWithdraw = $atmWithdraw->plus($give);
            }
            $exchange = new Exchange($give, $exchangeReceive);
        }

        $rows = [];
        foreach ($document->rows as $row) {
            $id = $row->envelopeId;
            if (!isset($takeOut[$id]) && !isset($putIn[$id])) {
                continue;
            }
            $rows[] = new RowNotes(
                $id,
                $takeOut[$id] ?? Notes::none(),
                $putIn[$id][0] ?? Notes::none(),
                $putIn[$id][1] ?? Notes::none(),
            );
        }

        return new NotesPlan(
            $rows,
            $atmWithdraw,
            Money::ofKopecks($withdrawUnits * Denomination::UNIT_KOPECKS),
            $pool->minus($existingTotal),
            $exchange,
            $issues,
        );
    }

    /**
     * Раскладывает имеющиеся купюры по конвертам в два приёма.
     *
     * Сначала купюры от 500 ₽: ими закрывается наибольшая возможная сумма. Купюры 500, 1 000
     * и 2 000 ₽ делят друг друга нацело, поэтому для них достаточно раскладки от крупных
     * к мелким. Купюра 5 000 ₽ не кратна 2 000 ₽, поэтому число пятитысячных в каждом конверте
     * перебирается: шесть тысяч лучше закрыть тремя купюрами по 2 000, чем одной по 5 000
     * с остатком.
     *
     * Затем купюры 200 и 100 ₽ — в то, чего конвертам ещё не хватает: сначала 200, потом 100.
     *
     * Крупные купюры идут первыми, даже если мелкими удалось бы закрыть на сотню больше:
     * 500 ₽ не кратны 200 ₽, и после крупных купюр в конверте может остаться нечётное число
     * сотен. Если сотенных купюр на такие остатки не хватило, раскладка уступает наилучшей
     * не больше чем на 100 ₽ на каждый такой конверт. Когда купюр по 200 ₽ среди имеющихся
     * нет или сотенных хватает, раскладка наилучшая.
     *
     * @param array<string, int> $needs конверт => сколько нужно, в шагах по 100 ₽
     * @return array<string, Notes> конверт => какие имеющиеся купюры в него положить
     */
    private static function place(Notes $pool, array $needs): array
    {
        $have5 = $pool->count(Denomination::R5000);
        $have2 = $pool->count(Denomination::R2000);
        $have1 = $pool->count(Denomination::R1000);
        $have05 = $pool->count(Denomination::R500);

        $ids = array_map(strval(...), array_keys($needs));
        // Крупным купюрам доступна только часть суммы, кратная 500 ₽.
        $large = array_map(static fn (int $units): int => intdiv($units, 5), array_values($needs));
        $thousands = array_map(static fn (int $steps): int => intdiv($steps, 2), $large);
        $halves = array_sum(array_map(static fn (int $steps): int => $steps % 2, $large));

        // $most2[k] — сколько купюр по 2 000 помещается, если пятитысячных разложено k.
        $most2 = [0 => 0];
        $choices = [];
        foreach ($thousands as $slots) {
            $next = [];
            $choice = [];
            foreach ($most2 as $used5 => $twos) {
                for ($fives = min(intdiv($slots, 5), $have5 - $used5); $fives >= 0; $fives--) {
                    $candidate = $twos + intdiv($slots - 5 * $fives, 2);
                    $key = $used5 + $fives;
                    if (!isset($next[$key]) || $candidate > $next[$key]) {
                        $next[$key] = $candidate;
                        $choice[$key] = $fives;
                    }
                }
            }
            $most2 = $next;
            $choices[] = $choice;
        }

        $bestValue = -1;
        $best5 = 0;
        $best2 = 0;
        $best1 = 0;
        $best05 = 0;
        foreach ($most2 as $used5 => $twos) {
            $used2 = min($have2, $twos);
            $free = array_sum($thousands) - 5 * $used5 - 2 * $used2;
            $used1 = min($have1, $free);
            $used05 = min($have05, 2 * ($free - $used1) + $halves);
            $value = 10 * $used5 + 4 * $used2 + 2 * $used1 + $used05;
            // При равной сумме — больше крупных купюр.
            if ($value > $bestValue || ($value === $bestValue && $used5 > $best5)) {
                [$bestValue, $best5, $best2, $best1, $best05] = [$value, $used5, $used2, $used1, $used05];
            }
        }

        // Сколько пятитысячных досталось каждому конверту.
        $fives = [];
        $left5 = $best5;
        for ($index = count($ids) - 1; $index >= 0; $index--) {
            $fives[$index] = $choices[$index][$left5];
            $left5 -= $fives[$index];
        }

        $left200 = $pool->count(Denomination::R200);
        $left100 = $pool->count(Denomination::R100);

        $placed = [];
        foreach ($ids as $index => $id) {
            $slots = $thousands[$index] - 5 * $fives[$index];
            $twos = min($best2, intdiv($slots, 2));
            $best2 -= $twos;
            $ones = min($best1, $slots - 2 * $twos);
            $best1 -= $ones;
            $halfNotes = min($best05, $large[$index] - 10 * $fives[$index] - 4 * $twos - 2 * $ones);
            $best05 -= $halfNotes;

            // Мелкие купюры — в остаток после крупных.
            $rest = $needs[$id] - 50 * $fives[$index] - 20 * $twos - 10 * $ones - 5 * $halfNotes;
            $twoHundreds = min($left200, intdiv($rest, 2));
            $left200 -= $twoHundreds;
            $hundreds = min($left100, $rest - 2 * $twoHundreds);
            $left100 -= $hundreds;

            $placed[$id] = Notes::of([
                Denomination::R5000->value => $fives[$index],
                Denomination::R2000->value => $twos,
                Denomination::R1000->value => $ones,
                Denomination::R500->value => $halfNotes,
                Denomination::R200->value => $twoHundreds,
                Denomination::R100->value => $hundreds,
            ]);
        }

        return $placed;
    }

    /** Набор на сумму от крупных купюр к мелким: так считается, если пользователь номиналы не назвал. */
    private static function largestFirst(int $units): Notes
    {
        $notes = Notes::none();
        foreach (Denomination::descending() as $denomination) {
            $count = intdiv($units, $denomination->units());
            $notes = $notes->add($denomination, $count);
            $units -= $count * $denomination->units();
        }

        return $notes;
    }
}

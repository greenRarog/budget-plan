<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests\Support;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeState;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Budget\Place;
use BudgetPlan\Core\Budget\PlaceBalance;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Money\Rounding;
use BudgetPlan\Core\Sheet\DocumentInput;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\Receipt;
use BudgetPlan\Core\Sheet\ReceiptKind;
use BudgetPlan\Core\Sheet\Reconciliation;
use BudgetPlan\Core\Sheet\RowInput;
use BudgetPlan\Core\Sheet\Withdrawal;
use BudgetPlan\Core\Sheet\WithdrawalKind;
use Random\Randomizer;

/** Случайные вымышленные бюджеты и листы для проверки свойств. */
final class RandomSheets
{
    private const int STEP = Rounding::STEP_KOPECKS;

    public static function state(Randomizer $random): BudgetState
    {
        $types = EnvelopeType::cases();
        $envelopes = [];
        $count = $random->getInt(2, 6);
        for ($i = 0; $i < $count; $i++) {
            $envelopes[] = new EnvelopeState(
                $i === 0 ? 'main' : 'e' . $i,
                $types[$random->getInt(0, count($types) - 1)],
                self::balance($random, false),
                self::balance($random, true),
            );
        }

        return new BudgetState($envelopes, 'main', Day::of('2026-11-20'));
    }

    public static function input(Randomizer $random, BudgetState $state): DocumentInput
    {
        $type = [DocumentType::Full, DocumentType::Quick, DocumentType::Revision][$random->getInt(0, 2)];

        $receipts = [];
        $total = 0;
        if ($type !== DocumentType::Revision) {
            $amount = $random->getInt(1, 600) * self::STEP + ($random->getInt(0, 3) === 0 ? $random->getInt(1, self::STEP - 1) : 0);
            $receipts[] = new Receipt('Работа', Money::ofKopecks($amount), Place::Bank, ReceiptKind::Income, false);
            $total += $amount;
            if ($random->getInt(0, 2) === 0) {
                $cash = $random->getInt(1, 100) * self::STEP;
                $receipts[] = new Receipt('Подработка', Money::ofKopecks($cash), Place::Cash);
                $total += $cash;
            }
        } elseif ($random->getInt(0, 3) === 0) {
            $amount = $random->getInt(1, 50) * self::STEP;
            $receipts[] = new Receipt('Сейф', Money::ofKopecks($amount), Place::Cash, ReceiptKind::StorageReturn);
            $total += $amount;
        }

        $rows = [];
        $left = $total;
        foreach ($state->envelopes as $envelope) {
            if ($envelope->id === 'main') {
                continue;
            }
            if ($type === DocumentType::Quick && $random->getInt(0, 1) === 0) {
                continue;
            }
            $plus = self::plus($random, $type, $envelope);
            $left -= $plus;
            $rows[] = new RowInput(
                $envelope->id,
                self::reconciliation($random, $type, $envelope->cash, false),
                self::reconciliation($random, $type, $envelope->bank, true),
                Money::ofKopecks($plus),
                Money::ofKopecks(self::transfer($random, $type, $envelope, $plus)),
                self::withdrawals($random, $type, $envelope),
            );
        }
        // Остаток распределения получает основной конверт и целиком оставляет на счёте.
        $untouched = $type === DocumentType::Quick ? Reconciliation::skipped() : Reconciliation::confirmed();
        $rows[] = new RowInput('main', $untouched, $untouched, Money::ofKopecks($left), Money::ofKopecks($left));

        return new DocumentInput($type, Day::of('2026-12-01'), $receipts, $rows);
    }

    private static function balance(Randomizer $random, bool $withKopecks): PlaceBalance
    {
        if ($random->getInt(0, 3) === 0) {
            return new PlaceBalance(Money::zero(), Money::zero(), Day::of('2026-11-20'));
        }
        $plan = $random->getInt(0, 200) * self::STEP;
        // Точный остаток отличается от планового меньше чем на половину шага.
        $half = intdiv(self::STEP, 2) - 1;
        $delta = $random->getInt(0, 2) === 0 ? 0 : $random->getInt(-$half, $half);
        if (!$withKopecks) {
            // Наличные — без копеек, с точностью до десяти рублей.
            $delta = intdiv($delta, 1_000) * 1_000;
        }

        return new PlaceBalance(Money::ofKopecks($plan), Money::ofKopecks(max(0, $plan + $delta)), Day::of('2026-11-20'));
    }

    private static function plus(Randomizer $random, DocumentType $type, EnvelopeState $envelope): int
    {
        $choice = $random->getInt(0, 5);
        if ($choice <= 1) {
            return 0;
        }
        if ($choice === 2 && $type !== DocumentType::Quick) {
            // Высвободить часть или все наличные конверта.
            $plan = $envelope->cash->plan->kopecks;

            return $random->getInt(0, 1) === 0 ? -$plan : -intdiv($plan, 2 * self::STEP) * self::STEP;
        }

        return $random->getInt(1, 150) * self::STEP;
    }

    private static function transfer(Randomizer $random, DocumentType $type, EnvelopeState $envelope, int $plus): int
    {
        $choice = $random->getInt(0, 5);
        if ($choice <= 2) {
            return 0;
        }
        if ($choice === 3 && $plus > 0) {
            return $random->getInt(0, 1) === 0 ? $plus : intdiv($plus, 2 * self::STEP) * self::STEP;
        }
        if ($choice === 4 && $type !== DocumentType::Quick) {
            // Вернуть из банка часть или всю цель.
            $plan = $envelope->bank->plan->kopecks;

            return $random->getInt(0, 1) === 0 ? -$plan : -intdiv($plan, 2 * self::STEP) * self::STEP;
        }

        return 0;
    }

    private static function reconciliation(
        Randomizer $random,
        DocumentType $type,
        PlaceBalance $balance,
        bool $withKopecks,
    ): Reconciliation {
        if ($type === DocumentType::Quick) {
            return Reconciliation::skipped();
        }
        $choice = $random->getInt(0, 9);
        if ($choice <= 5) {
            return Reconciliation::confirmed();
        }
        if ($choice === 6) {
            return Reconciliation::skipped();
        }
        $entered = max(0, $balance->exact->kopecks + $random->getInt(-300_000, 100_000));

        return Reconciliation::entered(Money::ofKopecks($withKopecks ? $entered : intdiv($entered, 1_000) * 1_000));
    }

    /** @return list<Withdrawal> */
    private static function withdrawals(Randomizer $random, DocumentType $type, EnvelopeState $envelope): array
    {
        if ($type === DocumentType::Quick || $random->getInt(0, 7) !== 0) {
            return [];
        }
        $place = $random->getInt(0, 1) === 0 ? Place::Cash : Place::Bank;
        $plan = $envelope->balance($place)->plan->kopecks;
        if ($plan === 0) {
            return [];
        }
        $amount = $random->getInt(0, 1) === 0 ? $plan : self::STEP;
        $kind = $random->getInt(0, 1) === 0 ? WithdrawalKind::Storage : WithdrawalKind::TargetExpense;

        return [new Withdrawal($place, Money::ofKopecks($amount), $kind, 'Назначение')];
    }
}

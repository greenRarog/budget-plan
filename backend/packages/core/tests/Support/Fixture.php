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
use BudgetPlan\Core\Sheet\CalculationResult;
use BudgetPlan\Core\Sheet\DocumentInput;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\Receipt;
use BudgetPlan\Core\Sheet\ReceiptKind;
use BudgetPlan\Core\Sheet\Reconciliation;
use BudgetPlan\Core\Sheet\RowInput;
use BudgetPlan\Core\Sheet\SheetCalculator;
use BudgetPlan\Core\Sheet\Withdrawal;
use BudgetPlan\Core\Sheet\WithdrawalKind;

/**
 * Короткая запись вымышленных данных для тестов. Суммы задаются в рублях.
 * Названия конвертов условные: main — основной, goal — банковская цель и так далее.
 */
final class Fixture
{
    public const string TODAY = '2026-12-22';
    public const string PREVIOUS = '2026-11-20';

    public static function rub(int $rubles): Money
    {
        return Money::ofRubles($rubles);
    }

    /** Конверт с остатками по учёту. Точный остаток по умолчанию равен плановому. */
    public static function env(
        string $id,
        int $cash = 0,
        int $bank = 0,
        EnvelopeType $type = EnvelopeType::Current,
        ?int $cashExact = null,
        ?int $bankExact = null,
        ?string $reconciledOn = self::PREVIOUS,
    ): EnvelopeState {
        $day = $reconciledOn === null ? null : Day::of($reconciledOn);

        return new EnvelopeState(
            $id,
            $type,
            new PlaceBalance(self::rub($cash), self::rub($cashExact ?? $cash), $day),
            new PlaceBalance(self::rub($bank), self::rub($bankExact ?? $bank), $day),
        );
    }

    /** @param list<EnvelopeState> $envelopes */
    public static function state(array $envelopes, ?string $main = 'main', ?string $last = self::PREVIOUS): BudgetState
    {
        return new BudgetState($envelopes, $main, $last === null ? null : Day::of($last));
    }

    /** Пустой бюджет до первого документа. */
    public static function emptyState(string ...$ids): BudgetState
    {
        $envelopes = [];
        foreach ($ids as $id) {
            $type = match ($id) {
                'reserve' => EnvelopeType::Reserve,
                'savings' => EnvelopeType::Savings,
                default => EnvelopeType::Current,
            };
            $envelopes[] = EnvelopeState::new($id, $type);
        }

        return new BudgetState($envelopes, in_array('main', $ids, true) ? 'main' : null, null);
    }

    /**
     * Строка листа. Сверка по умолчанию — «пройдено без изменений».
     *
     * @param ?int $cash введённый остаток наличными в рублях
     * @param ?int $bank введённый остаток в банке; для основного конверта — видимый баланс счёта
     * @param list<Withdrawal> $withdrawals
     */
    public static function row(
        string $id,
        int $plus = 0,
        int $transfer = 0,
        ?int $cash = null,
        ?int $bank = null,
        array $withdrawals = [],
        bool $skipped = false,
    ): RowInput {
        $recon = static fn (?int $entered): Reconciliation => match (true) {
            $skipped => Reconciliation::skipped(),
            $entered === null => Reconciliation::confirmed(),
            default => Reconciliation::entered(self::rub($entered)),
        };

        return new RowInput($id, $recon($cash), $recon($bank), self::rub($plus), self::rub($transfer), $withdrawals);
    }

    /** Строка быстрой раскладки: без сверки. */
    public static function quickRow(string $id, int $plus, int $transfer = 0): RowInput
    {
        return self::row($id, $plus, $transfer, skipped: true);
    }

    public static function bankIncome(int $rubles, bool $credited = true): Receipt
    {
        return new Receipt('Работа', self::rub($rubles), Place::Bank, ReceiptKind::Income, $credited);
    }

    public static function cashIncome(int $rubles): Receipt
    {
        return new Receipt('Подработка', self::rub($rubles), Place::Cash);
    }

    public static function storageReturn(int $rubles, Place $place = Place::Cash): Receipt
    {
        return new Receipt('Сейф', self::rub($rubles), $place, ReceiptKind::StorageReturn);
    }

    public static function toStorage(int $rubles, Place $place = Place::Cash): Withdrawal
    {
        return new Withdrawal($place, self::rub($rubles), WithdrawalKind::Storage, 'Сейф');
    }

    public static function toTarget(int $rubles, Place $place = Place::Cash): Withdrawal
    {
        return new Withdrawal($place, self::rub($rubles), WithdrawalKind::TargetExpense, 'Поездка');
    }

    /**
     * @param list<Receipt> $receipts
     * @param list<RowInput> $rows
     */
    public static function calc(
        BudgetState $state,
        DocumentType $type,
        array $receipts,
        array $rows,
        string $date = self::TODAY,
        string $today = self::TODAY,
    ): CalculationResult {
        return SheetCalculator::calculate(
            $state,
            new DocumentInput($type, Day::of($date), $receipts, $rows),
            Day::of($today),
        );
    }
}

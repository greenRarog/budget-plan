<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;

/** Период дайджеста: месяц, квартал, год или всё время. Произвольных периодов нет (R10). */
final readonly class Period
{
    private function __construct(public ?Day $from, public ?Day $to)
    {
    }

    public static function month(int $year, int $month): self
    {
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Месяц от 1 до 12.');
        }

        return self::months($year, $month, 1);
    }

    public static function quarter(int $year, int $quarter): self
    {
        if ($quarter < 1 || $quarter > 4) {
            throw new InvalidArgumentException('Квартал от 1 до 4.');
        }

        return self::months($year, ($quarter - 1) * 3 + 1, 3);
    }

    public static function year(int $year): self
    {
        return self::months($year, 1, 12);
    }

    public static function allTime(): self
    {
        return new self(null, null);
    }

    public function contains(Day $day): bool
    {
        if ($this->from !== null && $day->isBefore($this->from)) {
            return false;
        }

        return $this->to === null || !$day->isAfter($this->to);
    }

    private static function months(int $year, int $firstMonth, int $count): self
    {
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $firstMonth));
        $end = $start->modify(sprintf('+%d months', $count))->modify('-1 day');

        return new self(Day::of($start->format('Y-m-d')), Day::of($end->format('Y-m-d')));
    }
}

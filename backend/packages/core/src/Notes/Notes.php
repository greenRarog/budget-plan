<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

use BudgetPlan\Core\Money\Money;
use InvalidArgumentException;

/** Набор купюр: сколько штук каждого номинала. */
final readonly class Notes
{
    /** @var array<int, int> номинал в рублях => количество; только ненулевые, от крупных к мелким */
    public array $counts;

    /** @param array<int, int> $counts */
    private function __construct(array $counts)
    {
        $normalized = [];
        foreach (Denomination::descending() as $denomination) {
            $count = $counts[$denomination->value] ?? 0;
            if ($count < 0) {
                throw new InvalidArgumentException('Количество купюр не может быть отрицательным.');
            }
            if ($count > 0) {
                $normalized[$denomination->value] = $count;
            }
        }
        $this->counts = $normalized;
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** @param array<int, int> $counts номинал в рублях => количество */
    public static function of(array $counts): self
    {
        foreach (array_keys($counts) as $value) {
            if (Denomination::tryFrom($value) === null) {
                throw new InvalidArgumentException('Неизвестный номинал купюры.');
            }
        }

        return new self($counts);
    }

    public function count(Denomination $denomination): int
    {
        return $this->counts[$denomination->value] ?? 0;
    }

    public function add(Denomination $denomination, int $count): self
    {
        $counts = $this->counts;
        $counts[$denomination->value] = ($counts[$denomination->value] ?? 0) + $count;

        return new self($counts);
    }

    public function plus(self $other): self
    {
        $counts = $this->counts;
        foreach ($other->counts as $value => $count) {
            $counts[$value] = ($counts[$value] ?? 0) + $count;
        }

        return new self($counts);
    }

    public function minus(self $other): self
    {
        $counts = $this->counts;
        foreach ($other->counts as $value => $count) {
            $counts[$value] = ($counts[$value] ?? 0) - $count;
        }

        return new self($counts);
    }

    /** Сумма набора в шагах по 100 ₽. */
    public function units(): int
    {
        $units = 0;
        foreach ($this->counts as $value => $count) {
            $units += Denomination::from($value)->units() * $count;
        }

        return $units;
    }

    public function total(): Money
    {
        return Money::ofKopecks($this->units() * Denomination::UNIT_KOPECKS);
    }

    public function pieces(): int
    {
        return array_sum($this->counts);
    }

    public function isEmpty(): bool
    {
        return $this->counts === [];
    }
}

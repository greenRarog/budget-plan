<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;

/** Календарная дата без времени и часового пояса, в виде ГГГГ-ММ-ДД. */
final readonly class Day
{
    private function __construct(public string $iso)
    {
    }

    public static function of(string $iso): self
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
        if ($parsed === false || $parsed->format('Y-m-d') !== $iso) {
            throw new InvalidArgumentException('Дата должна иметь вид ГГГГ-ММ-ДД.');
        }

        return new self($iso);
    }

    public function isBefore(self $other): bool
    {
        return $this->iso < $other->iso;
    }

    public function isAfter(self $other): bool
    {
        return $this->iso > $other->iso;
    }

    public function equals(self $other): bool
    {
        return $this->iso === $other->iso;
    }
}

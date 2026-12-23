<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Money;

use OverflowException;

/**
 * Сумма в целых копейках. Плавающая точка не используется нигде.
 */
final readonly class Money
{
    public const int KOPECKS_IN_RUBLE = 100;

    private function __construct(public int $kopecks)
    {
    }

    public static function ofKopecks(int $kopecks): self
    {
        return new self($kopecks);
    }

    public static function ofRubles(int $rubles): self
    {
        return new self(self::checked($rubles * self::KOPECKS_IN_RUBLE));
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function sum(self ...$items): self
    {
        $total = 0;
        foreach ($items as $item) {
            $total = self::checked($total + $item->kopecks);
        }

        return new self($total);
    }

    public function plus(self $other): self
    {
        return new self(self::checked($this->kopecks + $other->kopecks));
    }

    public function minus(self $other): self
    {
        return new self(self::checked($this->kopecks - $other->kopecks));
    }

    public function negated(): self
    {
        return new self(-$this->kopecks);
    }

    /** Положительная часть: сама сумма, если она больше нуля, иначе ноль. */
    public function positivePart(): self
    {
        return new self(max($this->kopecks, 0));
    }

    /** Отрицательная часть со знаком плюс: модуль суммы, если она ниже нуля, иначе ноль. */
    public function negativePart(): self
    {
        return new self(max(-$this->kopecks, 0));
    }

    public function isZero(): bool
    {
        return $this->kopecks === 0;
    }

    public function isNegative(): bool
    {
        return $this->kopecks < 0;
    }

    public function isPositive(): bool
    {
        return $this->kopecks > 0;
    }

    public function equals(self $other): bool
    {
        return $this->kopecks === $other->kopecks;
    }

    public function isMultipleOf(int $stepKopecks): bool
    {
        return $this->kopecks % $stepKopecks === 0;
    }

    private static function checked(int|float $value): int
    {
        if (!is_int($value)) {
            throw new OverflowException('Сумма вышла за пределы целого числа.');
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Budget;

/** Типы конвертов заданы приложением (R03). По ним считается «отложено». */
enum EnvelopeType: string
{
    case Current = 'current';
    case Future = 'future';
    case Reserve = 'reserve';
    case Savings = 'savings';

    /** Накопления и резерв входят в расчёт «отложено». */
    public function countsAsSaved(): bool
    {
        return $this === self::Reserve || $this === self::Savings;
    }
}

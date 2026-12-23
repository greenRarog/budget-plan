<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Budget;

/** Место хранения денег конверта (R04). */
enum Place: string
{
    case Cash = 'cash';
    case Bank = 'bank';
}

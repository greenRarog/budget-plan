<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

enum WithdrawalKind: string
{
    /** На хранение вне бюджета, например в сейф. Входит в «отложено». */
    case Storage = 'storage';
    /** На целевой расход. */
    case TargetExpense = 'target_expense';
}

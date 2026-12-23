<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

enum ReconciliationStatus: string
{
    /** Пройдено без изменений: остаток подтверждён. */
    case Confirmed = 'confirmed';
    /** Введён новый остаток. */
    case Entered = 'entered';
    /** «Не сверял»: остаток и дата сверки остаются прежними. */
    case Skipped = 'skipped';
}

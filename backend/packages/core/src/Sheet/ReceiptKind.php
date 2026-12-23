<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

enum ReceiptKind: string
{
    case Income = 'income';
    /** Возврат из хранения распределяется как поступление, но доходом не считается (R07). */
    case StorageReturn = 'storage_return';
}

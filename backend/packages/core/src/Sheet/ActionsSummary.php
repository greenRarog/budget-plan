<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

use BudgetPlan\Core\Money\Money;

/**
 * Сводка действий по документу. Купюры и порядок шагов добавляются на втором этапе.
 */
final readonly class ActionsSummary
{
    /**
     * @param Money $atmNet выше нуля — снять в банкомате, ниже — внести
     * @param list<GoalTransfer> $goalTransfers
     * @param ?Money $mainLeavePlan сколько остаётся на основном счёте по плану; null, если основного конверта нет
     * @param Money $cashRoundingDrift погрешность округления наличных при опустошении конвертов
     * @param bool $mainBalanceVerified баланс основного счёта сверен в этом документе
     */
    public function __construct(
        public Money $atmNet,
        public array $goalTransfers,
        public ?Money $mainLeavePlan,
        public ?Money $mainLeaveExact,
        public Money $cashRoundingDrift,
        public bool $mainBalanceVerified,
    ) {
    }

    public function withdrawFromAtm(): Money
    {
        return $this->atmNet->positivePart();
    }

    public function depositToAtm(): Money
    {
        return $this->atmNet->negativePart();
    }
}

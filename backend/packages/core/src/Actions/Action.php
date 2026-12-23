<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Actions;

use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Notes\Notes;
use BudgetPlan\Core\Sheet\WithdrawalKind;

final readonly class Action
{
    /**
     * @param Money $plan сумма по плану
     * @param Money $actual сумма на деле; отличается, когда место опустошается целиком
     * @param ?Notes $notes купюры шага; для размена — что отдать
     * @param ?Notes $newNotes для конверта — какие из купюр новые, из банкомата; для размена — что получить
     */
    public function __construct(
        public ActionKind $kind,
        public Money $plan,
        public Money $actual,
        public ?string $envelopeId = null,
        public ?Notes $notes = null,
        public ?Notes $newNotes = null,
        public ?string $purpose = null,
        public ?WithdrawalKind $withdrawalKind = null,
    ) {
    }
}

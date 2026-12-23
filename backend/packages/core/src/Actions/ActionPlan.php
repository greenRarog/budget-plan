<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Actions;

use BudgetPlan\Core\Notes\NotesPlan;

final readonly class ActionPlan
{
    /**
     * @param list<Action> $actions шаги в порядке выполнения
     * @param bool $matchesSheet снятие минус внесение по купюрам равно рассчитанному по листу;
     *                           расходится только при суммах не кратных 100 ₽
     */
    public function __construct(
        public NotesPlan $notes,
        public array $actions,
        public bool $matchesSheet,
    ) {
    }

    /** @return list<Action> */
    public function of(ActionKind $kind): array
    {
        return array_values(array_filter($this->actions, static fn (Action $action): bool => $action->kind === $kind));
    }
}

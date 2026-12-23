<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/** Размен: банкомат не выдаёт нужных купюр, часть снятого меняется на мелкие. */
final readonly class Exchange
{
    /**
     * @param ?Notes $give что отдать на размен из снятого; null, если банкомат не выдаёт и эту сумму
     * @param Notes $receive что получить
     */
    public function __construct(
        public ?Notes $give,
        public Notes $receive,
    ) {
    }
}

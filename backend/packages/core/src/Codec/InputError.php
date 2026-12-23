<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Codec;

/** Ошибка формы: путь к полю и код. Введённое значение в ошибку не попадает. */
final readonly class InputError
{
    public function __construct(
        public string $path,
        public string $code,
    ) {
    }
}

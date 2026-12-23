<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Sheet;

/** Виды документов (R05–R07, F06). */
enum DocumentType: string
{
    /** Начальная ревизия: только ввод остатков, они не доход. */
    case Initial = 'initial';
    /** Полная раскладка: сверка, поступления, распределение, изъятия. */
    case Full = 'full';
    /** Быстрая раскладка: поступление и пополнение выбранных конвертов без сверки. */
    case Quick = 'quick';
    /** Ревизия: сверка, перераспределение и изъятия без дохода. */
    case Revision = 'revision';

    public function reconciles(): bool
    {
        return $this !== self::Quick;
    }
}

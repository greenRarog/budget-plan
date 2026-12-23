<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tree;

/** Узел дерева: группа или конверт. Деньги лежат только в конвертах. */
enum NodeKind: string
{
    case Group = 'group';
    case Envelope = 'envelope';
}

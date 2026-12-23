<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tree;

final readonly class TreeError
{
    public function __construct(
        public TreeErrorCode $code,
        public ?string $nodeId = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tree;

use BudgetPlan\Core\Budget\EnvelopeType;

/** Группа или конверт в дереве владельца. Порядок задаётся положением в списке. */
final readonly class TreeNode
{
    public function __construct(
        public string $id,
        public NodeKind $kind,
        public string $name,
        public ?string $parentId = null,
        public ?EnvelopeType $type = null,
        public bool $archived = false,
    ) {
    }

    public function isEnvelope(): bool
    {
        return $this->kind === NodeKind::Envelope;
    }
}

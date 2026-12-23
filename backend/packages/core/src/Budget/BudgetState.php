<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Budget;

use BudgetPlan\Core\Calendar\Day;
use InvalidArgumentException;

/**
 * Текущее состояние бюджета: активные конверты в порядке листа.
 *
 * Банковская часть основного конверта соответствует основному счёту (R04, F09).
 */
final readonly class BudgetState
{
    /** @var array<string, EnvelopeState> */
    public array $envelopes;

    /** @param list<EnvelopeState> $envelopes */
    public function __construct(
        array $envelopes,
        public ?string $mainEnvelopeId,
        public ?Day $lastDocumentDate,
    ) {
        $indexed = [];
        foreach ($envelopes as $envelope) {
            if (isset($indexed[$envelope->id])) {
                throw new InvalidArgumentException('Конверт указан дважды.');
            }
            $indexed[$envelope->id] = $envelope;
        }
        if ($mainEnvelopeId !== null && !isset($indexed[$mainEnvelopeId])) {
            throw new InvalidArgumentException('Основной конверт отсутствует в списке.');
        }
        $this->envelopes = $indexed;
    }

    public function envelope(string $id): ?EnvelopeState
    {
        return $this->envelopes[$id] ?? null;
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/** Купюры одной строки: что вынуть из конверта и что в него положить. */
final readonly class RowNotes
{
    /**
     * @param Notes $takeOut вынуть из конверта
     * @param Notes $putInExisting положить из уже имеющихся: вынутых из других конвертов и пришедших наличными
     * @param Notes $putInNew положить из снятых в банкомате или полученных разменом
     */
    public function __construct(
        public string $envelopeId,
        public Notes $takeOut,
        public Notes $putInExisting,
        public Notes $putInNew,
    ) {
    }

    public function putIn(): Notes
    {
        return $this->putInExisting->plus($this->putInNew);
    }
}

<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

/**
 * Что пользователь сообщает о купюрах. Номиналы спрашиваются только там,
 * где наличные перекладываются или пришли на руки (R08, F14).
 */
final readonly class NotesInput
{
    /**
     * @param list<Denomination> $atmDenominations какие купюры выдаёт банкомат
     * @param array<string, Notes> $released конверт => купюры, которые из него вынимаются
     * @param array<int, Notes> $receiptNotes номер поступления в документе => купюры наличного поступления
     */
    public function __construct(
        public array $atmDenominations,
        public array $released = [],
        public array $receiptNotes = [],
    ) {
    }

    public static function defaults(): self
    {
        return new self(Denomination::descending());
    }
}

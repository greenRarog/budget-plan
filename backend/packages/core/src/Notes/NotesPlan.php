<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Notes;

use BudgetPlan\Core\Money\Money;

final readonly class NotesPlan
{
    /**
     * @param list<RowNotes> $rows строки, в которых наличные меняются
     * @param Notes $atmWithdraw какие купюры снять
     * @param Money $atmWithdrawAmount сумма снятия; совпадает с суммой купюр, если банкомат может её выдать
     * @param Notes $atmDeposit какие купюры внести
     * @param list<NotesIssue> $issues
     */
    public function __construct(
        public array $rows,
        public Notes $atmWithdraw,
        public Money $atmWithdrawAmount,
        public Notes $atmDeposit,
        public ?Exchange $exchange,
        public array $issues,
    ) {
    }

    public function row(string $envelopeId): ?RowNotes
    {
        foreach ($this->rows as $row) {
            if ($row->envelopeId === $envelopeId) {
                return $row;
            }
        }

        return null;
    }

    public function has(NotesIssueCode $code): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue->code === $code) {
                return true;
            }
        }

        return false;
    }
}

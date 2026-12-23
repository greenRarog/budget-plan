<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Tests\Support;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Sheet\ComputedDocument;
use BudgetPlan\Core\Sheet\DocumentType;
use BudgetPlan\Core\Sheet\Receipt;
use BudgetPlan\Core\Sheet\RowInput;
use PHPUnit\Framework\Assert;

/** Цепочка документов одного вымышленного бюджета: каждый следующий считается от состояния предыдущего. */
final class Ledger
{
    /** @var list<ComputedDocument> */
    public array $documents = [];

    public function __construct(public BudgetState $state)
    {
    }

    /**
     * @param list<Receipt> $receipts
     * @param list<RowInput> $rows
     */
    public function post(DocumentType $type, string $date, array $receipts, array $rows): ComputedDocument
    {
        $result = Fixture::calc($this->state, $type, $receipts, $rows, $date);
        $codes = array_map(static fn ($violation) => $violation->code->value, $result->violations);
        Assert::assertSame([], $codes, 'Документ от ' . $date . ' должен фиксироваться.');
        Assert::assertNotNull($result->stateAfter);

        $this->state = $result->stateAfter;
        $this->documents[] = $result->document;

        return $result->document;
    }
}

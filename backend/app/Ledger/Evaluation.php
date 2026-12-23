<?php

namespace App\Ledger;

use BudgetPlan\Core\Actions\ActionPlan;
use BudgetPlan\Core\Codec\DocumentCodec;
use BudgetPlan\Core\Codec\InputError;
use BudgetPlan\Core\Codec\PlanCodec;
use BudgetPlan\Core\Codec\ReadInput;
use BudgetPlan\Core\Sheet\CalculationResult;

/** Результат проверки и расчёта формы документа. Ничего не записывает. */
final readonly class Evaluation
{
    public function __construct(
        public ReadInput $read,
        public ?CalculationResult $result,
        public ?ActionPlan $plan,
    ) {
    }

    public function isValid(): bool
    {
        return $this->read->isValid() && $this->result !== null && $this->result->isValid() && $this->plan !== null;
    }

    /** @return list<array{path: string, code: string}> */
    public function formErrors(): array
    {
        return array_map(
            static fn (InputError $error): array => ['path' => $error->path, 'code' => $error->code],
            $this->read->errors,
        );
    }

    /** @return list<array<string, mixed>> */
    public function violations(): array
    {
        return array_map(PlanCodec::violation(...), $this->result?->violations ?? []);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'valid' => $this->isValid(),
            'formErrors' => $this->formErrors(),
            'violations' => $this->violations(),
            'document' => $this->result === null ? null : DocumentCodec::encode($this->result->document),
            'plan' => $this->plan === null ? null : PlanCodec::encode($this->plan),
        ];
    }
}

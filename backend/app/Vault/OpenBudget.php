<?php

namespace App\Vault;

/**
 * Расшифрованный бюджет на время одного запроса. Ключ данных живёт только в памяти
 * и затирается, когда объект больше не нужен.
 */
final class OpenBudget
{
    /** @param array<string, mixed> $state */
    public function __construct(
        public readonly string $budgetId,
        public readonly int $stateVersion,
        public readonly int $keyVersion,
        public readonly array $state,
        #[\SensitiveParameter] private ?string $dataKey,
    ) {
    }

    public function dataKey(): string
    {
        return (string) $this->dataKey;
    }

    public function __destruct()
    {
        if ($this->dataKey !== null) {
            sodium_memzero($this->dataKey);
        }
    }

    /** Ключ и содержимое не должны попасть в журнал или дамп переменных. */
    public function __debugInfo(): array
    {
        return ['budgetId' => $this->budgetId, 'stateVersion' => $this->stateVersion];
    }
}

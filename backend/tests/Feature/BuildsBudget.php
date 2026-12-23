<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Сборка вымышленного бюджета через сервер: конверты, строки листа, фиксация. */
trait BuildsBudget
{
    private string $today;

    /** @return array<string, mixed> */
    private static function envelope(string $id, string $name, string $type = 'current', ?string $parent = null, bool $archived = false): array
    {
        return ['id' => $id, 'kind' => 'envelope', 'name' => $name, 'parentId' => $parent, 'type' => $type, 'archived' => $archived];
    }

    /** @return array<string, mixed> */
    private static function group(string $id, string $name, ?string $parent = null): array
    {
        return ['id' => $id, 'kind' => 'group', 'name' => $name, 'parentId' => $parent, 'type' => null];
    }

    /** @return array<string, mixed> */
    private static function income(string $amount, string $place = 'bank', bool $credited = true, string $source = 'Работа'): array
    {
        return ['source' => $source, 'amount' => $amount, 'place' => $place, 'kind' => 'income', 'alreadyCredited' => $credited];
    }

    /**
     * Строка листа. Остаток без значения подтверждается, со значением — вводится заново.
     *
     * @param list<array<string, mixed>> $withdrawals
     * @return array<string, mixed>
     */
    private static function row(string $id, string $plus = '', string $transfer = '', ?string $cash = null, ?string $bank = null, array $withdrawals = []): array
    {
        $place = static fn (?string $amount): array => $amount === null
            ? ['status' => 'confirmed']
            : ['status' => 'entered', 'amount' => $amount];

        return [
            'envelopeId' => $id, 'cash' => $place($cash), 'bank' => $place($bank),
            'plus' => $plus, 'transfer' => $transfer, 'withdrawals' => $withdrawals,
        ];
    }

    /**
     * @param list<array<string, mixed>> $receipts
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function form(string $type, array $receipts, array $rows, ?string $date = null): array
    {
        return ['type' => $type, 'date' => $date ?? $this->today, 'receipts' => $receipts, 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function budget(): array
    {
        return $this->getJson('/api/budget')->assertOk()->json();
    }

    private function version(): int
    {
        return $this->budget()['stateVersion'];
    }

    /** @param array<string, mixed> $form */
    private function commit(array $form, ?string $key = null, ?int $version = null): TestResponse
    {
        return $this->postJson('/api/budget/documents', [
            'form' => $form,
            'stateVersion' => $version ?? $this->version(),
            'requestKey' => $key ?? (string) Str::uuid(),
        ]);
    }

    /** @return array<string, array<string, int>> итоги конвертов по идентификатору */
    private function balances(): array
    {
        return array_column($this->budget()['tree'], 'totals', 'id');
    }
}

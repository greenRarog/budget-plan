<?php

declare(strict_types=1);

namespace BudgetPlan\Core\Codec;

use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeState;
use BudgetPlan\Core\Budget\PlaceBalance;
use BudgetPlan\Core\Calendar\Day;
use BudgetPlan\Core\Money\Money;
use BudgetPlan\Core\Tree\EnvelopeTree;

/** Запись остатков бюджета. Пустые конверты не хранятся. */
final class LedgerCodec
{
    /** @return array{plan: int, exact: int, reconciledOn: ?string} */
    public static function encodeBalance(PlaceBalance $balance): array
    {
        return [
            'plan' => $balance->plan->kopecks,
            'exact' => $balance->exact->kopecks,
            'reconciledOn' => $balance->reconciledOn?->iso,
        ];
    }

    /** @param array{plan: int, exact: int, reconciledOn?: ?string} $data */
    public static function decodeBalance(array $data): PlaceBalance
    {
        return new PlaceBalance(
            Money::ofKopecks($data['plan']),
            Money::ofKopecks($data['exact']),
            ($data['reconciledOn'] ?? null) === null ? null : Day::of($data['reconciledOn']),
        );
    }

    /**
     * @return array<string, array{cash: array<string, mixed>, bank: array<string, mixed>}>
     */
    public static function encodeBalances(BudgetState $state): array
    {
        $balances = [];
        foreach ($state->envelopes as $envelope) {
            $untouched = $envelope->canBeArchived()
                && $envelope->cash->reconciledOn === null
                && $envelope->bank->reconciledOn === null;
            if (!$untouched) {
                $balances[$envelope->id] = [
                    'cash' => self::encodeBalance($envelope->cash),
                    'bank' => self::encodeBalance($envelope->bank),
                ];
            }
        }

        return $balances;
    }

    /**
     * Состояние для расчёта: действующие конверты дерева в порядке показа со своими остатками.
     * Архивные конверты пусты и в расчёт не входят.
     *
     * @param array<string, array{cash: array<string, mixed>, bank: array<string, mixed>}> $balances
     */
    public static function state(EnvelopeTree $tree, array $balances, ?string $mainEnvelopeId, ?string $lastDocumentDate): BudgetState
    {
        $envelopes = [];
        foreach ($tree->envelopes() as $node) {
            $stored = $balances[$node->id] ?? null;
            $envelopes[] = new EnvelopeState(
                $node->id,
                $node->type,
                $stored === null ? PlaceBalance::empty() : self::decodeBalance($stored['cash']),
                $stored === null ? PlaceBalance::empty() : self::decodeBalance($stored['bank']),
            );
        }

        return new BudgetState(
            $envelopes,
            $mainEnvelopeId,
            $lastDocumentDate === null ? null : Day::of($lastDocumentDate),
        );
    }
}

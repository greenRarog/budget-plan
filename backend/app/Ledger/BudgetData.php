<?php

namespace App\Ledger;

use App\Vault\IntegrityViolation;
use BudgetPlan\Core\Budget\BudgetState;
use BudgetPlan\Core\Budget\EnvelopeType;
use BudgetPlan\Core\Codec\LedgerCodec;
use BudgetPlan\Core\Notes\Denomination;
use BudgetPlan\Core\Tree\EnvelopeTree;
use BudgetPlan\Core\Tree\NodeKind;
use BudgetPlan\Core\Tree\TreeNode;

/**
 * Расшифрованное содержимое бюджета: настройки, дерево конвертов, остатки и служебный учёт документов.
 * Существует только в памяти на время запроса.
 */
final class BudgetData
{
    public const int SCHEMA = 3;
    private const int REMEMBERED = 30;
    /** Все номиналы до схемы 3, когда купюр 200 и 100 ₽ в подборе ещё не было. */
    private const array ALL_NOTES_BEFORE_SCHEMA_3 = [5000, 2000, 1000, 500];

    /**
     * @param array{timezone: string, atmDenominations: list<int>} $settings
     * @param array<string, true> $used конверты, которые встречались в документах
     * @param array{balances: array<string, mixed>, lastDocumentDate: ?string, habits: array<string, mixed>, sources: list<string>, purposes: list<string>} $ledger
     * @param list<int> $documentSequences порядковая метка записи каждого документа по его номеру
     * @param ?array{key: string, number: int} $lastDeletion
     */
    public function __construct(
        public array $settings,
        public EnvelopeTree $tree,
        public ?string $mainEnvelopeId,
        public array $used,
        public array $ledger,
        public array $documentSequences,
        public int $nextSequence,
        public ?array $lastDeletion,
    ) {
    }

    /** @param array<string, mixed> $state */
    public static function fromArray(array $state): self
    {
        $nodes = [];
        foreach ($state['tree'] ?? [] as $node) {
            $nodes[] = new TreeNode(
                $node['id'],
                NodeKind::from($node['kind']),
                $node['name'],
                $node['parentId'],
                $node['type'] === null ? null : EnvelopeType::from($node['type']),
                $node['archived'],
            );
        }
        [$tree, $errors] = EnvelopeTree::build($nodes);
        if ($tree === null || $errors !== []) {
            throw new IntegrityViolation();
        }

        return new self(
            self::upgradeSettings($state['settings'], $state['schema'] ?? 1),
            $tree,
            $state['mainEnvelopeId'] ?? null,
            array_fill_keys($state['used'] ?? [], true),
            $state['ledger'] ?? self::emptyLedger(),
            $state['documentSequences'] ?? [],
            $state['nextSequence'] ?? 1,
            $state['lastDeletion'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    public static function initial(string $timezone): array
    {
        return [
            'schema' => self::SCHEMA,
            'settings' => ['timezone' => $timezone, 'atmDenominations' => self::allNotes()],
        ];
    }

    /** @return list<int> все номиналы от крупных к мелким */
    public static function allNotes(): array
    {
        return array_map(static fn (Denomination $note): int => $note->value, Denomination::descending());
    }

    /**
     * Бюджет, созданный до появления купюр 200 и 100 ₽. Если банкомат в нём выдавал все прежние
     * номиналы, он выдаёт и новые: «все» остаётся «все». Список, который владелец сократил сам,
     * не меняется. В базу новое значение попадает при следующей записи бюджета.
     *
     * @param array{timezone: string, atmDenominations: list<int>} $settings
     * @return array{timezone: string, atmDenominations: list<int>}
     */
    private static function upgradeSettings(array $settings, int $schema): array
    {
        if ($schema < 3 && $settings['atmDenominations'] === self::ALL_NOTES_BEFORE_SCHEMA_3) {
            $settings['atmDenominations'] = self::allNotes();
        }

        return $settings;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'settings' => $this->settings,
            'tree' => self::encodeTree($this->tree),
            'mainEnvelopeId' => $this->mainEnvelopeId,
            'used' => array_map(strval(...), array_keys($this->used)),
            'ledger' => $this->ledger,
            'documentSequences' => $this->documentSequences,
            'nextSequence' => $this->nextSequence,
            'lastDeletion' => $this->lastDeletion,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function encodeTree(EnvelopeTree $tree): array
    {
        return array_map(static fn (TreeNode $node): array => [
            'id' => $node->id,
            'kind' => $node->kind->value,
            'name' => $node->name,
            'parentId' => $node->parentId,
            'type' => $node->type?->value,
            'archived' => $node->archived,
        ], $tree->nodes);
    }

    /** @return array{balances: array<string, mixed>, lastDocumentDate: ?string, habits: array<string, mixed>, sources: list<string>, purposes: list<string>} */
    public static function emptyLedger(): array
    {
        return ['balances' => [], 'lastDocumentDate' => null, 'habits' => [], 'sources' => [], 'purposes' => []];
    }

    public function documentCount(): int
    {
        return count($this->documentSequences);
    }

    /** Состояние для расчёта: действующие конверты с остатками. */
    public function budgetState(): BudgetState
    {
        return LedgerCodec::state(
            $this->tree,
            $this->ledger['balances'],
            $this->mainEnvelopeId,
            $this->ledger['lastDocumentDate'],
        );
    }

    /** @return list<Denomination> */
    public function atmDenominations(): array
    {
        return array_map(Denomination::from(...), $this->settings['atmDenominations']);
    }

    /**
     * Возвращает из архива конверты, в которых по остаткам снова лежат деньги.
     * Так бывает, когда последний документ, опустошивший конверт, изменён или удалён.
     */
    public function reviveEnvelopesWithMoney(): void
    {
        $nodes = [];
        $changed = false;
        foreach ($this->tree->nodes as $node) {
            $stored = $this->ledger['balances'][$node->id] ?? null;
            $holdsMoney = $stored !== null && (
                $stored['cash']['plan'] !== 0 || $stored['cash']['exact'] !== 0
                || $stored['bank']['plan'] !== 0 || $stored['bank']['exact'] !== 0
            );
            if ($node->archived && $holdsMoney) {
                $node = new TreeNode($node->id, $node->kind, $node->name, $node->parentId, $node->type, false);
                $changed = true;
            }
            $nodes[] = $node;
        }
        if ($changed) {
            [$tree] = EnvelopeTree::build($nodes);
            $this->tree = $tree ?? $this->tree;
        }
    }

    /**
     * Запоминает названия источников или назначений: из последнего документа сверху, в порядке ввода, без повторов.
     *
     * @param list<string> $known
     * @param list<string> $fresh
     * @return list<string>
     */
    public static function remember(array $known, array $fresh): array
    {
        $result = [];
        foreach ([...$fresh, ...$known] as $name) {
            $name = trim($name);
            if ($name !== '' && !in_array(mb_strtolower($name), array_map(mb_strtolower(...), $result), true)) {
                $result[] = $name;
            }
        }

        return array_slice($result, 0, self::REMEMBERED);
    }
}

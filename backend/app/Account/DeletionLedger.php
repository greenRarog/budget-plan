<?php

namespace App\Account;

use RuntimeException;

/**
 * Журнал удалений. Хранится отдельно от базы и её копий: восстановленная копия не знает
 * об удалениях, сделанных после неё, и журнал позволяет повторить их.
 *
 * В строке только случайные идентификаторы аккаунта и бюджета и время. Адреса почты,
 * названий и сумм в журнале нет.
 */
final class DeletionLedger
{
    public function __construct(private readonly string $path)
    {
    }

    /** Проверяет до начала удаления, что запись в журнал возможна. Ничего не пишет. */
    public function prepare(): void
    {
        $this->close($this->handle());
    }

    public function append(string $userId, ?string $budgetId): void
    {
        $line = json_encode([
            'deletedAt' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'userId' => $userId,
            'budgetId' => $budgetId,
        ], JSON_THROW_ON_ERROR) . "\n";

        $handle = $this->handle();
        try {
            // Запись доводится до диска: после неё удаление считается состоявшимся.
            if (!flock($handle, LOCK_EX) || fwrite($handle, $line) !== strlen($line) || !fflush($handle) || !fsync($handle)) {
                throw new RuntimeException('Не удалось записать журнал удалений.');
            }
        } finally {
            $this->close($handle);
        }
    }

    /**
     * Все записи журнала по порядку. Повреждённая строка — отказ: молча пропустить удаление нельзя.
     *
     * @return list<array{deletedAt: string, userId: string, budgetId: ?string}>
     */
    public function entries(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $lines = file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException('Не удалось прочитать журнал удалений.');
        }
        $entries = [];
        foreach ($lines as $index => $line) {
            $entry = json_decode($line, true);
            $valid = is_array($entry)
                && is_string($entry['deletedAt'] ?? null)
                && self::isId($entry['userId'] ?? null)
                && (($entry['budgetId'] ?? null) === null || self::isId($entry['budgetId']));
            if (!$valid) {
                throw new RuntimeException('Журнал удалений повреждён: строка ' . ($index + 1) . '.');
            }
            $entries[] = ['deletedAt' => $entry['deletedAt'], 'userId' => $entry['userId'], 'budgetId' => $entry['budgetId'] ?? null];
        }

        return $entries;
    }

    private static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) === 1;
    }

    /** @return resource */
    private function handle()
    {
        $folder = dirname($this->path);
        if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new RuntimeException('Нет каталога для журнала удалений.');
        }
        $fresh = !file_exists($this->path);
        $handle = @fopen($this->path, 'ab');
        if ($handle === false) {
            throw new RuntimeException('Журнал удалений недоступен для записи.');
        }
        if ($fresh) {
            @chmod($this->path, 0600);
        }

        return $handle;
    }

    /** @param resource $handle */
    private function close($handle): void
    {
        @flock($handle, LOCK_UN);
        fclose($handle);
    }
}

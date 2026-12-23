<?php

namespace App\Keys;

/**
 * Сервис ключей. У каждого бюджета в нём свой ключ, который наружу не выдаётся:
 * сервис только оборачивает и разворачивает ключ данных бюджета.
 *
 * Реализация одна для всех окружений. Запасного пути через общий ключ приложения нет:
 * если сервис недоступен, операция завершается отказом.
 */
interface KeyService
{
    /** Создаёт ключ бюджета. */
    public function createKey(string $budgetId): void;

    /** Оборачивает ключ данных ключом бюджета. */
    public function wrap(string $budgetId, #[\SensitiveParameter] string $dataKey): string;

    /** Разворачивает ключ данных. */
    public function unwrap(string $budgetId, string $wrappedKey): string;

    /** Выпускает новую версию ключа бюджета. Прежние обёртки остаются читаемыми до переоборачивания. */
    public function rotate(string $budgetId): void;

    /** Переоборачивает ключ данных последней версией ключа бюджета, не раскрывая его приложению. */
    public function rewrap(string $budgetId, string $wrappedKey): string;

    /** Есть ли у бюджета ключ в сервисе ключей. */
    public function has(string $budgetId): bool;

    /**
     * Уничтожает ключ бюджета. После этого его данные не расшифровать ни из базы, ни из её копий.
     * Повтор для уже уничтоженного ключа — не ошибка: удаление аккаунта можно довести до конца.
     */
    public function destroy(string $budgetId): void;
}

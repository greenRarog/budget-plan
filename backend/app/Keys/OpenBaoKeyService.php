<?php

namespace App\Keys;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/** Ключи бюджетов в OpenBao, модуль Transit. Обращение по HTTP без отдельного пакета-клиента. */
final class OpenBaoKeyService implements KeyService
{
    public function __construct(
        private readonly Factory $http,
        private readonly string $url,
        private readonly string $tokenFile,
        private readonly string $mount,
        private readonly float $timeout,
    ) {
    }

    public function createKey(string $budgetId): void
    {
        $this->send('post', 'keys/' . $this->name($budgetId), ['type' => 'aes256-gcm96']);
    }

    public function wrap(string $budgetId, #[\SensitiveParameter] string $dataKey): string
    {
        $response = $this->send('post', 'encrypt/' . $this->name($budgetId), ['plaintext' => base64_encode($dataKey)]);

        return $this->field($response, 'ciphertext');
    }

    public function unwrap(string $budgetId, string $wrappedKey): string
    {
        $response = $this->send('post', 'decrypt/' . $this->name($budgetId), ['ciphertext' => $wrappedKey]);
        $dataKey = base64_decode($this->field($response, 'plaintext'), true);
        if ($dataKey === false) {
            throw KeyServiceUnavailable::because('неожиданный ответ');
        }

        return $dataKey;
    }

    public function rotate(string $budgetId): void
    {
        $this->send('post', 'keys/' . $this->name($budgetId) . '/rotate');
    }

    public function rewrap(string $budgetId, string $wrappedKey): string
    {
        $response = $this->send('post', 'rewrap/' . $this->name($budgetId), ['ciphertext' => $wrappedKey]);

        return $this->field($response, 'ciphertext');
    }

    public function has(string $budgetId): bool
    {
        try {
            $response = $this->client()->send('GET', $this->mount . '/keys/' . $this->name($budgetId));
        } catch (ConnectionException) {
            throw KeyServiceUnavailable::because('нет соединения');
        }
        if ($response->successful()) {
            return true;
        }
        // «Ключа нет» сервис сообщает кодом 404 с пустым списком ошибок. Любой другой ответ,
        // в том числе 404 от неверного адреса хранилища, — отказ, а не «ключ уничтожен».
        if ($response->status() === 404 && $response->json('errors') === []) {
            return false;
        }
        throw KeyServiceUnavailable::because('код ' . $response->status());
    }

    public function destroy(string $budgetId): void
    {
        if (!$this->has($budgetId)) {
            return;
        }
        $this->send('post', 'keys/' . $this->name($budgetId) . '/config', ['deletion_allowed' => true]);
        $this->send('delete', 'keys/' . $this->name($budgetId));
    }

    private function name(string $budgetId): string
    {
        return 'budget-' . $budgetId;
    }

    /** @param array<string, mixed> $payload */
    private function send(string $method, string $path, array $payload = []): Response
    {
        try {
            // Сервис ключей различает регистр: метод передаётся заглавными буквами.
            $response = $this->client()->send(strtoupper($method), $this->mount . '/' . $path, $payload === [] ? [] : ['json' => $payload]);
        } catch (ConnectionException) {
            throw KeyServiceUnavailable::because('нет соединения');
        }
        if (!$response->successful()) {
            // Тело ответа в сообщение не попадает: в нём может оказаться шифртекст.
            throw KeyServiceUnavailable::because('код ' . $response->status());
        }

        return $response;
    }

    private function client(): PendingRequest
    {
        $token = is_readable($this->tokenFile) ? trim((string) file_get_contents($this->tokenFile)) : '';
        if ($token === '') {
            throw KeyServiceUnavailable::because('нет токена доступа');
        }

        return $this->http
            ->baseUrl(rtrim($this->url, '/') . '/v1')
            ->withHeaders(['X-Vault-Token' => $token])
            ->acceptJson()
            ->connectTimeout($this->timeout)
            ->timeout($this->timeout);
    }

    private function field(Response $response, string $name): string
    {
        $value = $response->json('data.' . $name);
        if (!is_string($value) || $value === '') {
            throw KeyServiceUnavailable::because('неожиданный ответ');
        }

        return $value;
    }
}

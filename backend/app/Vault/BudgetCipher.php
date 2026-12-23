<?php

namespace App\Vault;

/**
 * Шифрование записей бюджета ключом данных: XChaCha20-Poly1305 из расширения sodium.
 *
 * Каждая запись привязана к своему месту дополнительными данными (бюджет, вид записи,
 * номер, версия ключа), поэтому её нельзя подставить в другой бюджет или вернуть
 * на место старую версию. Длина открытого текста выравнивается, чтобы размер записи
 * не выдавал, например, число конвертов.
 */
class BudgetCipher
{
    private const string FORMAT = "\x01";
    private const int BLOCK = 4096;

    public function newKey(): string
    {
        return sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
    }

    public function encrypt(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $plaintext, string $binding): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            sodium_pad($plaintext, self::BLOCK),
            $binding,
            $nonce,
            $key,
        );

        return base64_encode(self::FORMAT . $nonce . $ciphertext);
    }

    public function decrypt(#[\SensitiveParameter] string $key, string $record, string $binding): string
    {
        $raw = base64_decode($record, true);
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($raw === false || strlen($raw) <= 1 + $nonceLength || $raw[0] !== self::FORMAT) {
            throw new IntegrityViolation();
        }
        try {
            $padded = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($raw, 1 + $nonceLength),
                $binding,
                substr($raw, 1, $nonceLength),
                $key,
            );
            if ($padded === false) {
                throw new IntegrityViolation();
            }

            return sodium_unpad($padded, self::BLOCK);
        } catch (\SodiumException) {
            throw new IntegrityViolation();
        }
    }
}

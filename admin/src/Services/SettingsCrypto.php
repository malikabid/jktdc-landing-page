<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Symmetric authenticated encryption for secret module settings
 * using libsodium secretbox (XSalsa20-Poly1305).
 */
class SettingsCrypto
{
    private const PREFIX = 'enc:v1:';

    private string $rawKey;

    public function __construct(?string $encodedKey = null)
    {
        // Without the sodium extension the SODIUM_* constants are undefined and every
        // encrypt or decrypt call would fail with a fatal error. Report it clearly instead.
        if (!extension_loaded('sodium')) {
            throw new SettingsKeyException(
                'The PHP sodium extension is not enabled on this server. Enable it, then try again.'
            );
        }

        $raw = $encodedKey ?? (string) ($_ENV['APP_SETTINGS_KEY'] ?? '');
        $this->rawKey = $this->parseKey($raw);
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    public function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }

        if ($this->rawKey === '') {
            throw new SettingsKeyException('APP_SETTINGS_KEY is not configured or invalid.');
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $this->rawKey);

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    public function decrypt(?string $payload): string
    {
        if ($payload === null || $payload === '') {
            return '';
        }

        if ($this->rawKey === '') {
            throw new SettingsKeyException('APP_SETTINGS_KEY is not configured or invalid.');
        }

        if (!str_starts_with($payload, self::PREFIX)) {
            throw new SettingsKeyException('Encrypted setting payload has an invalid prefix.');
        }

        $decoded = base64_decode(substr($payload, strlen(self::PREFIX)), true);
        if ($decoded === false) {
            throw new SettingsKeyException('Encrypted setting payload is not valid base64.');
        }

        $minLength = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if (strlen($decoded) < $minLength) {
            throw new SettingsKeyException('Encrypted setting payload is truncated.');
        }

        $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, $this->rawKey);
        if ($plaintext === false) {
            throw new SettingsKeyException('Failed to decrypt setting value.');
        }

        return $plaintext;
    }

    /**
     * Mask sensitive values (such as bank account numbers) before logging or display.
     */
    public static function mask(?string $value, int $visibleTail = 4): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $length = strlen($value);
        if ($length <= $visibleTail) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - $visibleTail) . substr($value, -$visibleTail);
    }

    private function parseKey(string $key): string
    {
        $trimmed = trim($key);
        if ($trimmed === '') {
            return '';
        }

        if (str_starts_with($trimmed, 'base64:')) {
            $decoded = base64_decode(substr($trimmed, 7), true);
            if ($decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                return $decoded;
            }
            throw new SettingsKeyException('APP_SETTINGS_KEY base64 value must decode to 32 bytes.');
        }

        if (ctype_xdigit($trimmed) && strlen($trimmed) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES * 2) {
            $decoded = hex2bin($trimmed);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        if (strlen($trimmed) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $trimmed;
        }

        throw new SettingsKeyException(
            'APP_SETTINGS_KEY must be a 32-byte key (base64:<44 chars>, 64 hex chars, or 32 raw bytes).'
        );
    }
}

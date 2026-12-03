<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Raised when secret settings cannot be encrypted or decrypted: the
 * APP_SETTINGS_KEY is missing or malformed, or stored ciphertext does not match it.
 *
 * Messages never contain the key or any secret value. Controllers catch this type
 * to return a clear server error, instead of letting it look like an auth failure.
 */
class SettingsKeyException extends RuntimeException
{
}

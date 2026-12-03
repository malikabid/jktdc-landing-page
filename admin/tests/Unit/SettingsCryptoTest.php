<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SettingsCrypto;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SettingsCryptoTest extends TestCase
{
    public function testEncryptAndDecryptRoundTripWithBase64Key(): void
    {
        $key = SettingsCrypto::generateKey();
        $crypto = new SettingsCrypto($key);

        $secret = 'super-secret-smtp-pass-!@#$%';
        $encrypted = $crypto->encrypt($secret);

        $this->assertNotSame($secret, $encrypted);
        $this->assertStringStartsWith('enc:v1:', $encrypted);
        $this->assertSame($secret, $crypto->decrypt($encrypted));
    }

    public function testEncryptUsesRandomNonceEachTime(): void
    {
        $crypto = new SettingsCrypto(SettingsCrypto::generateKey());

        $first = $crypto->encrypt('same-value');
        $second = $crypto->encrypt('same-value');

        $this->assertNotSame($first, $second);
        $this->assertSame('same-value', $crypto->decrypt($first));
        $this->assertSame('same-value', $crypto->decrypt($second));
    }

    public function testEmptyStringPassesThroughAsEmpty(): void
    {
        $crypto = new SettingsCrypto(SettingsCrypto::generateKey());

        $this->assertSame('', $crypto->encrypt(''));
        $this->assertSame('', $crypto->decrypt(''));
        $this->assertSame('', $crypto->decrypt(null));
    }

    public function testDecryptFailsWithWrongKey(): void
    {
        $cryptoA = new SettingsCrypto(SettingsCrypto::generateKey());
        $cryptoB = new SettingsCrypto(SettingsCrypto::generateKey());

        $encrypted = $cryptoA->encrypt('123456789012');

        $this->expectException(RuntimeException::class);
        $cryptoB->decrypt($encrypted);
    }

    public function testDecryptFailsOnTamperedCiphertext(): void
    {
        $crypto = new SettingsCrypto(SettingsCrypto::generateKey());
        $encrypted = $crypto->encrypt('bank-account-9988');

        $tampered = substr($encrypted, 0, -2) . 'AA';

        $this->expectException(RuntimeException::class);
        $crypto->decrypt($tampered);
    }

    public function testInvalidKeyLengthThrows(): void
    {
        $this->expectException(RuntimeException::class);
        new SettingsCrypto('too-short');
    }

    public function testMissingKeyThrowsOnEncrypt(): void
    {
        $crypto = new SettingsCrypto('');

        $this->expectException(RuntimeException::class);
        $crypto->encrypt('secret');
    }

    public function testMaskHidesLeadingCharacters(): void
    {
        $this->assertSame('******7890', SettingsCrypto::mask('1234567890'));
        $this->assertSame('***', SettingsCrypto::mask('123'));
        $this->assertSame('', SettingsCrypto::mask(''));
        $this->assertSame('', SettingsCrypto::mask(null));
    }
}

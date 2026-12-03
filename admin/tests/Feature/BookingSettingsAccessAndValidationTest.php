<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ModuleSetting;
use App\Models\SettingsAudit;

final class BookingSettingsAccessAndValidationTest extends BookingAppTestCase
{
    public function testUnauthenticatedRequestsReturn401(): void
    {
        $this->assertSame(401, $this->request('GET', '/api/booking-settings')->getStatusCode());
        $this->assertSame(401, $this->request('PUT', '/api/booking-settings', null, [])->getStatusCode());
        $this->assertSame(401, $this->request('POST', '/api/booking-settings/test-email', null, [])->getStatusCode());
    }

    public function testAdminAndEditorGet403OnEverySettingsRoute(): void
    {
        foreach ([$this->admin, $this->editor] as $nonSuperAdmin) {
            $this->assertSame(
                403,
                $this->request('GET', '/booking-settings', $nonSuperAdmin)->getStatusCode()
            );
            $this->assertSame(
                403,
                $this->request('GET', '/api/booking-settings', $nonSuperAdmin)->getStatusCode()
            );
            $this->assertSame(
                403,
                $this->request('PUT', '/api/booking-settings', $nonSuperAdmin, ['hold_hours' => 12])->getStatusCode()
            );
            $this->assertSame(
                403,
                $this->request(
                    'POST',
                    '/api/booking-settings/test-email',
                    $nonSuperAdmin,
                    ['recipient' => 'test@example.com']
                )->getStatusCode()
            );
        }
    }

    public function testSuperAdminCanViewSettingsTwigPage(): void
    {
        $res = $this->request('GET', '/booking-settings', $this->superAdmin);
        $this->assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        $this->assertStringContainsString('Booking Module Settings', $html);
        $this->assertStringContainsString('bank_account_number', $html);
        $this->assertStringContainsString('smtp_password', $html);
    }

    public function testSuperAdminCanViewAll21KeysWithoutSecretValues(): void
    {
        $res = $this->request('GET', '/api/booking-settings', $this->superAdmin);
        $this->assertSame(200, $res->getStatusCode());

        $data = $this->decodeJson($res);
        $this->assertCount(21, $data['settings']);
        $this->assertSame('15', $data['settings']['cancelled_expired_id_retention_days']['value']);
        $this->assertSame('90', $data['settings']['payment_proof_retention_days']['value']);
        $this->assertFalse($data['settings']['bank_account_number']['is_set']);
        $this->assertFalse($data['settings']['smtp_password']['is_set']);
        $this->assertSame('', $data['settings']['bank_account_number']['value']);
        $this->assertSame('', $data['settings']['smtp_password']['value']);
    }

    public function testValidationRejectsOutOfBoundsValuesAndInvalidEncryption(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'settings' => [
                'offline_payment_enabled' => false,
                'smtp_port' => 70000,
                'hold_hours' => 200,
                'otp_expiry_minutes' => 0,
                'otp_max_attempts' => 25,
                'id_proof_retention_days' => 500,
                'cancelled_expired_id_retention_days' => 0,
                'payment_proof_retention_days' => 500,
                'guest_min_lead_days' => 45,
                'smtp_encryption' => 'rot13',
                'mail_from_address' => 'not-an-email',
            ],
        ]);

        $this->assertSame(422, $res->getStatusCode());
        $data = $this->decodeJson($res);
        $this->assertArrayHasKey('smtp_port', $data['errors']);
        $this->assertArrayHasKey('hold_hours', $data['errors']);
        $this->assertArrayHasKey('otp_expiry_minutes', $data['errors']);
        $this->assertArrayHasKey('otp_max_attempts', $data['errors']);
        $this->assertArrayHasKey('id_proof_retention_days', $data['errors']);
        $this->assertArrayHasKey('cancelled_expired_id_retention_days', $data['errors']);
        $this->assertArrayHasKey('payment_proof_retention_days', $data['errors']);
        $this->assertArrayHasKey('guest_min_lead_days', $data['errors']);
        $this->assertArrayHasKey('smtp_encryption', $data['errors']);
        $this->assertArrayHasKey('mail_from_address', $data['errors']);
    }

    public function testOfflinePaymentRequiresAllBankAndUpiFields(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'settings' => [
                'offline_payment_enabled' => true,
                'bank_account_name' => 'DOTK Account',
                'bank_name' => 'J&K Bank',
                'bank_account_number' => '',
                'bank_ifsc' => 'JAKA0SRINAG',
                'upi_id' => '',
            ],
        ]);

        $this->assertSame(422, $res->getStatusCode());
        $data = $this->decodeJson($res);
        $this->assertArrayHasKey('offline_payment_enabled', $data['errors']);
        $this->assertStringContainsString('bank_account_number', $data['errors']['offline_payment_enabled']);
        $this->assertStringContainsString('upi_id', $data['errors']['offline_payment_enabled']);
    }

    public function testSuperAdminCanUpdateAllSettingsEncryptsSecretsAndLogsAudit(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'settings' => [
                'module_enabled' => true,
                'offline_payment_enabled' => true,
                'bank_account_name' => 'Directorate of Tourism Kashmir',
                'bank_name' => 'J&K Bank',
                'bank_account_number' => '001122334455',
                'bank_ifsc' => 'jaka0srinag',
                'upi_id' => 'dotk@jkb',
                'hold_hours' => 48,
                'otp_expiry_minutes' => 15,
                'otp_max_attempts' => 3,
                'id_proof_retention_days' => 45,
                'cancelled_expired_id_retention_days' => 20,
                'payment_proof_retention_days' => 120,
                'guest_min_lead_days' => 2,
                'smtp_host' => 'smtp.example.gov.in',
                'smtp_port' => 465,
                'smtp_encryption' => 'ssl',
                'smtp_username' => 'bookings@dotk.gov.in',
                'smtp_password' => 'smtp-pass-987',
                'mail_from_address' => 'bookings@dotk.gov.in',
                'mail_from_name' => 'J&K Tourism',
            ],
        ]);

        $this->assertSame(200, $res->getStatusCode());
        $bodyText = (string) $res->getBody();
        $this->assertStringNotContainsString('001122334455', $bodyText);
        $this->assertStringNotContainsString('smtp-pass-987', $bodyText);

        // Stored encrypted at rest
        $storedAcct = ModuleSetting::getValue(ModuleSetting::KEY_BANK_ACCOUNT_NUMBER);
        $storedSmtp = ModuleSetting::getValue(ModuleSetting::KEY_SMTP_PASSWORD);
        $this->assertStringStartsWith('enc:v1:', $storedAcct);
        $this->assertStringStartsWith('enc:v1:', $storedSmtp);
        $this->assertSame('001122334455', $this->crypto->decrypt($storedAcct));
        $this->assertSame('smtp-pass-987', $this->crypto->decrypt($storedSmtp));

        // IFSC normalized uppercase
        $this->assertSame('JAKA0SRINAG', ModuleSetting::getValue(ModuleSetting::KEY_BANK_IFSC));

        // GET shows is_set=true without echoing values
        $getRes = $this->request('GET', '/api/booking-settings', $this->superAdmin);
        $getBody = (string) $getRes->getBody();
        $this->assertStringNotContainsString('001122334455', $getBody);
        $this->assertStringNotContainsString('smtp-pass-987', $getBody);
        $getData = $this->decodeJson($getRes);
        $this->assertTrue($getData['settings']['bank_account_number']['is_set']);
        $this->assertTrue($getData['settings']['smtp_password']['is_set']);
        $this->assertSame('', $getData['settings']['bank_account_number']['value']);

        // Blank secret on subsequent PUT keeps stored secret untouched
        $keepRes = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'settings' => [
                'offline_payment_enabled' => true,
                'bank_account_number' => '',
                'smtp_password' => '',
            ],
        ]);
        $this->assertSame(200, $keepRes->getStatusCode());
        $this->assertSame('001122334455', $this->crypto->decrypt(
            ModuleSetting::getValue(ModuleSetting::KEY_BANK_ACCOUNT_NUMBER)
        ));

        // Explicit clear clears smtp_password and records 'cleared' audit row
        $clearRes = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'settings' => ['smtp_password' => ''],
            'clear_smtp_password' => true,
        ]);
        $this->assertSame(200, $clearRes->getStatusCode());
        $this->assertSame('', ModuleSetting::getValue(ModuleSetting::KEY_SMTP_PASSWORD));

        $clearedAudit = SettingsAudit::where('key', ModuleSetting::KEY_SMTP_PASSWORD)
            ->orderBy('id', 'desc')
            ->first();
        $this->assertNotNull($clearedAudit);
        $this->assertSame(SettingsAudit::ACTION_CLEARED, $clearedAudit->action);
        $this->assertSame($this->superAdmin->id, $clearedAudit->actor_user_id);
    }

    public function testSendTestEmailEnforcesRateLimit(): void
    {
        for ($i = 0; $i < \App\Services\RateLimiter::TEST_EMAIL_USER_MAX; $i++) {
            $res = $this->request('POST', '/api/booking-settings/test-email', $this->superAdmin, [
                'recipient' => 'check@example.com',
            ]);
            $this->assertSame(200, $res->getStatusCode());
        }

        $blocked = $this->request('POST', '/api/booking-settings/test-email', $this->superAdmin, [
            'recipient' => 'check@example.com',
        ]);
        $this->assertSame(429, $blocked->getStatusCode());
        $this->assertNotEmpty($blocked->getHeaderLine('Retry-After'));
    }
}

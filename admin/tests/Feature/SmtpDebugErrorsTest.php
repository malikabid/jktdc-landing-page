<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ModuleSetting;
use App\Services\MailDeliveryException;

final class SmtpDebugErrorsTest extends BookingAppTestCase
{
    private function setDebugErrors(string $value): void
    {
        ModuleSetting::where('key', ModuleSetting::KEY_SMTP_DEBUG_ERRORS)->update(['value' => $value]);
    }

    private function failWithSmtpError(): void
    {
        $this->testMailFailure = new MailDeliveryException('Email delivery failed', [
            'exception' => 'PHPMailer\\PHPMailer\\Exception',
            'error_info' => 'SMTP Error: Could not connect to SMTP host.',
            'smtp_code' => 421,
        ]);
    }

    public function testFailureShowsOnlyGenericMessageWhenDebugIsOff(): void
    {
        $this->setDebugErrors('false');
        $this->failWithSmtpError();

        $res = $this->request('POST', '/api/booking-settings/test-email', $this->superAdmin, [
            'recipient' => 'check@example.com',
        ]);

        $this->assertSame(400, $res->getStatusCode());
        $body = $this->decodeJson($res);
        $this->assertSame('Email delivery failed', $body['error']);
        $this->assertArrayNotHasKey('details', $body);
    }

    public function testFailureReturnsFullDetailsWhenDebugIsOn(): void
    {
        $this->setDebugErrors('true');
        $this->failWithSmtpError();

        $res = $this->request('POST', '/api/booking-settings/test-email', $this->superAdmin, [
            'recipient' => 'check@example.com',
        ]);

        $this->assertSame(400, $res->getStatusCode());
        $details = $this->decodeJson($res)['details'];
        $this->assertSame('PHPMailer\\PHPMailer\\Exception', $details['exception']);
        $this->assertSame('SMTP Error: Could not connect to SMTP host.', $details['error_info']);
        $this->assertSame(421, $details['smtp_code']);
        $this->assertArrayNotHasKey('password', $details);
    }

    public function testDebugDetailsAreNotWrittenToEmailLogs(): void
    {
        $this->setDebugErrors('true');
        $this->failWithSmtpError();

        $this->request('POST', '/api/booking-settings/test-email', $this->superAdmin, [
            'recipient' => 'check@example.com',
        ]);

        $this->assertCount(0, $this->capturedEmails);
    }

    public function testOnlySuperAdminCanTurnDebugErrorsOn(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->admin, [
            'smtp_debug_errors' => true,
        ]);

        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('false', ModuleSetting::getValue(ModuleSetting::KEY_SMTP_DEBUG_ERRORS));
    }

    public function testSuperAdminCanSaveDebugErrorsSetting(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'smtp_debug_errors' => true,
            'offline_payment_enabled' => false,
        ]);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('true', ModuleSetting::getValue(ModuleSetting::KEY_SMTP_DEBUG_ERRORS));
    }
}

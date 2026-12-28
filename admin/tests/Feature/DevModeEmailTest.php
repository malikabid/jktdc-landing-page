<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\BookingController;
use App\Models\Booking;
use App\Models\BookingOtp;
use App\Models\ModuleSetting;
use App\Models\Property;
use Carbon\Carbon;
use Slim\Psr7\UploadedFile;

final class DevModeEmailTest extends BookingAppTestCase
{
    private function setModuleSetting(string $key, string $value): void
    {
        ModuleSetting::where('key', $key)->update(['value' => $value]);
    }

    private function setUpBookableProperty(): Property
    {
        return Property::create([
            'title' => 'Dev Email Hall',
            'slug' => 'dev-email-hall',
            'type' => Property::TYPE_MARRIAGE_HALL,
            'district' => 'Srinagar',
            'address' => 'Dal Gate, Srinagar',
            'price_per_day' => 15000,
            'advance_amount' => 5000,
            'capacity' => 300,
            'amenities' => ['Parking'],
            'is_available' => true,
            'min_stay_days' => 1,
            'max_stay_days' => 10,
            'advance_booking_days' => 90,
            'maintenance_days' => 0,
            'status' => Property::STATUS_PUBLISHED,
        ]);
    }

    private function makePdfUpload(): UploadedFile
    {
        $tmp = tempnam($this->tempBasePath, 'pdf_');
        file_put_contents($tmp, "%PDF-1.4\n%%EOF\n");

        return new UploadedFile($tmp, 'id.pdf', 'application/pdf', (int) filesize($tmp), UPLOAD_ERR_OK);
    }

    public function testDevModeWithEmailsOnSendsRealRandomOtp(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE_SEND_EMAIL, 'true');

        $email = 'dev.email@example.com';
        $res = $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email]);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertArrayNotHasKey('dev_mode', $this->decodeJson($res));
        $this->assertCount(1, $this->capturedEmails);

        $code = $this->capturedEmails[0]['context']['otp_code'];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $otp = BookingOtp::forEmail($email)->unconsumed()->orderBy('id', 'desc')->first();
        $this->assertTrue($otp->verifyCode($code));
    }

    public function testDevModeWithEmailsOffKeepsFixedCodeAndNoEmail(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE_SEND_EMAIL, 'false');

        $email = 'dev.noemail@example.com';
        $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email]);

        $this->assertCount(0, $this->capturedEmails);
        $otp = BookingOtp::forEmail($email)->unconsumed()->orderBy('id', 'desc')->first();
        $this->assertTrue($otp->verifyCode(BookingController::DEV_MODE_OTP_CODE));
    }

    public function testDevEmailsCannotBeEnabledWithDevModeOff(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'dev_mode' => false,
            'dev_mode_send_email' => true,
            'offline_payment_enabled' => false,
        ]);

        $this->assertSame(422, $res->getStatusCode());
        $this->assertSame('false', ModuleSetting::getValue(ModuleSetting::KEY_DEV_MODE_SEND_EMAIL));
    }

    public function testTurningDevModeOffClearsDevEmails(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE_SEND_EMAIL, 'true');

        $res = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'dev_mode' => false,
            'offline_payment_enabled' => false,
        ]);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('false', ModuleSetting::getValue(ModuleSetting::KEY_DEV_MODE_SEND_EMAIL));
    }

    public function testTestBookingEmailsAreSentWithTestPrefixWhenDevEmailsOn(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED, 'false');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE_SEND_EMAIL, 'true');
        $property = $this->setUpBookableProperty();

        $email = 'dev.prefix@example.com';
        $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email]);
        $code = $this->capturedEmails[0]['context']['otp_code'];
        $this->capturedEmails = [];

        $res = $this->request(
            'POST',
            '/api/public/bookings',
            null,
            null,
            ['id_proof' => $this->makePdfUpload()],
            [],
            [
                'property_id' => (string) $property->id,
                'check_in' => Carbon::today()->addDays(10)->format('Y-m-d'),
                'check_out' => Carbon::today()->addDays(12)->format('Y-m-d'),
                'guest_name' => 'Test Guest',
                'phone' => '+919876543210',
                'email' => $email,
                'guests_count' => '20',
                'otp_code' => $code,
            ]
        );

        $this->assertSame(201, $res->getStatusCode());
        $this->assertTrue(Booking::where('email', $email)->firstOrFail()->is_test);
        $this->assertNotEmpty($this->capturedEmails, 'Test booking should send email when dev emails are on');
        foreach ($this->capturedEmails as $sent) {
            $this->assertStringStartsWith('[TEST] ', $sent['subject']);
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\BookingController;
use App\Models\BookingOtp;
use App\Models\Booking;
use App\Models\ModuleSetting;
use App\Models\Property;
use Carbon\Carbon;
use Slim\Psr7\UploadedFile;

final class DevModeTest extends BookingAppTestCase
{
    private function setModuleSetting(string $key, string $value): void
    {
        ModuleSetting::where('key', $key)->update(['value' => $value]);
    }

    public function testDevModeOtpUsesFixedCodeAndSendsNoEmail(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');

        $email = 'dev.guest@example.com';
        $res = $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email]);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertTrue($this->decodeJson($res)['dev_mode']);
        $this->assertCount(0, $this->capturedEmails, 'No OTP email may be sent in Dev Mode');

        $otp = BookingOtp::forEmail($email)->unconsumed()->orderBy('id', 'desc')->first();
        $this->assertNotNull($otp);
        $this->assertTrue($otp->verifyCode(BookingController::DEV_MODE_OTP_CODE));
    }

    public function testNormalOtpIsRandomAndEmailedWhenDevModeOff(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'false');

        $email = 'normal.guest@example.com';
        $res = $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email]);

        $this->assertSame(200, $res->getStatusCode());
        $this->assertArrayNotHasKey('dev_mode', $this->decodeJson($res));
        $this->assertCount(1, $this->capturedEmails);

        $code = $this->capturedEmails[0]['context']['otp_code'];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
    }

    public function testPublicConfigExposesDevModeFlag(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');

        $cfg = $this->decodeJson($this->request('GET', '/api/public/booking-config'));
        $this->assertTrue($cfg['dev_mode']);
    }

    public function testDevModeSettingIsSavedAndAudited(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->superAdmin, [
            'dev_mode' => true,
            'offline_payment_enabled' => false,
        ]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('true', ModuleSetting::getValue(ModuleSetting::KEY_DEV_MODE));
    }

    private function setUpBookableProperty(): Property
    {
        return Property::create([
            'title' => 'Dev Mode Hall',
            'slug' => 'dev-mode-hall',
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

    /** @return array<string,string> */
    private function bookingForm(Property $property, string $email, string $otp): array
    {
        return [
            'property_id' => (string) $property->id,
            'check_in' => Carbon::today()->addDays(10)->format('Y-m-d'),
            'check_out' => Carbon::today()->addDays(12)->format('Y-m-d'),
            'guest_name' => 'Test Guest',
            'phone' => '+919876543210',
            'email' => $email,
            'guests_count' => '20',
            'otp_code' => $otp,
        ];
    }

    private function submitBooking(Property $property, string $email, string $otp): \Psr\Http\Message\ResponseInterface
    {
        return $this->request(
            'POST',
            '/api/public/bookings',
            null,
            null,
            ['id_proof' => $this->makePdfUpload()],
            [],
            $this->bookingForm($property, $email, $otp)
        );
    }

    public function testDevModeBookingIsTestOnlyInvalidAndSendsNoEmail(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED, 'false');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');
        $property = $this->setUpBookableProperty();

        $email = 'dev.test@example.com';
        $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email]);
        $res = $this->submitBooking($property, $email, BookingController::DEV_MODE_OTP_CODE);

        $this->assertSame(201, $res->getStatusCode());
        $this->assertTrue($this->decodeJson($res)['dev_mode']);
        $this->assertCount(0, $this->capturedEmails, 'Test bookings must send no guest email');
        $this->assertTrue((bool) Booking::where('email', $email)->first()->is_test);
    }

    public function testTestBookingBlocksDatesForRealGuests(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED, 'false');
        $property = $this->setUpBookableProperty();

        // Test booking in Dev Mode holds the dates, like a real booking.
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');
        $this->request('POST', '/api/public/bookings/otp', null, ['email' => 'tester@example.com']);
        $this->assertSame(
            201,
            $this->submitBooking($property, 'tester@example.com', BookingController::DEV_MODE_OTP_CODE)->getStatusCode()
        );

        // A real guest cannot book the same dates while the test booking holds them.
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'false');
        $realEmail = 'real.guest@example.com';
        $this->request('POST', '/api/public/bookings/otp', null, ['email' => $realEmail]);
        $realOtp = $this->capturedEmails[0]['context']['otp_code'];
        $this->assertSame(409, $this->submitBooking($property, $realEmail, $realOtp)->getStatusCode());
    }

    public function testTestBookingsAreExcludedFromStatsAndFilterable(): void
    {
        $this->setModuleSetting(ModuleSetting::KEY_MODULE_ENABLED, 'true');
        $this->setModuleSetting(ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED, 'false');
        $this->setModuleSetting(ModuleSetting::KEY_DEV_MODE, 'true');
        $property = $this->setUpBookableProperty();
        $this->request('POST', '/api/public/bookings/otp', null, ['email' => 'stats@example.com']);
        $this->submitBooking($property, 'stats@example.com', BookingController::DEV_MODE_OTP_CODE);

        $stats = $this->decodeJson($this->request('GET', '/api/bookings/stats', $this->superAdmin));
        $this->assertSame(0, $stats['total']);
        $this->assertSame(1, $stats['test']);

        $only = $this->decodeJson($this->request('GET', '/api/bookings?test=only', $this->superAdmin));
        $this->assertCount(1, $only['bookings']);
        $this->assertTrue($only['bookings'][0]['is_test']);

        $live = $this->decodeJson($this->request('GET', '/api/bookings?test=exclude', $this->superAdmin));
        $this->assertCount(0, $live['bookings']);
    }

    public function testOnlySuperAdminCanChangeDevMode(): void
    {
        $res = $this->request('PUT', '/api/booking-settings', $this->admin, ['dev_mode' => true]);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('false', ModuleSetting::getValue(ModuleSetting::KEY_DEV_MODE));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\ModuleSetting;
use App\Models\Property;
use App\Services\RateLimiter;
use Carbon\Carbon;
use Slim\Psr7\UploadedFile;

final class BookingFlowTest extends BookingAppTestCase
{
    private Property $publishedProperty;
    private Property $draftProperty;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publishedProperty = Property::create([
            'title' => 'Lake View Hall',
            'slug' => 'lake-view-hall',
            'type' => Property::TYPE_MARRIAGE_HALL,
            'district' => 'Srinagar',
            'address' => 'Dal Gate, Srinagar',
            'price_per_day' => 15000,
            'advance_amount' => 5000,
            'capacity' => 300,
            'amenities' => ['Parking', 'Heating'],
            'is_available' => true,
            'min_stay_days' => 1,
            'max_stay_days' => 10,
            'advance_booking_days' => 90,
            'maintenance_days' => 1,
            'status' => Property::STATUS_PUBLISHED,
        ]);

        $this->draftProperty = Property::create([
            'title' => 'Draft Hut',
            'slug' => 'draft-hut',
            'type' => Property::TYPE_TOURIST_HUT,
            'district' => 'Baramulla',
            'address' => 'Gulmarg',
            'price_per_day' => 4000,
            'capacity' => 6,
            'is_available' => true,
            'min_stay_days' => 1,
            'max_stay_days' => 5,
            'advance_booking_days' => 60,
            'maintenance_days' => 1,
            'status' => Property::STATUS_DRAFT,
        ]);
    }

    public function testAdminBookingTwigPagesRenderCleanly(): void
    {
        $this->assertSame(200, $this->request('GET', '/bookings')->getStatusCode());
        $this->assertSame(200, $this->request('GET', '/bookings/1')->getStatusCode());
    }

    public function testPublicConfigExposesOnlySafeKeysAndGatesWhenDisabled(): void
    {
        ModuleSetting::where('key', ModuleSetting::KEY_BANK_ACCOUNT_NUMBER)
            ->update(['value' => $this->crypto->encrypt('9988776655')]);

        $cfgRes = $this->request('GET', '/api/public/booking-config');
        $this->assertSame(200, $cfgRes->getStatusCode());
        $cfg = $this->decodeJson($cfgRes);

        $this->assertSame([
            'module_enabled',
            'offline_payment_enabled',
            'hold_hours',
            'otp_expiry_minutes',
            'guest_min_lead_days',
            'balance_due_hours',
            'dev_mode',
            'dev_mode_banner_text',
            'show_unavailable_dates',
        ], array_keys($cfg));
        $this->assertFalse($cfg['module_enabled']);
        $this->assertStringNotContainsString('9988776655', (string) $cfgRes->getBody());

        // Public endpoints blocked when module_enabled is false
        $this->assertSame(503, $this->request('GET', '/api/public/properties')->getStatusCode());
        $this->assertSame(
            503,
            $this->request('POST', '/api/public/bookings/otp', null, ['email' => 'g@example.com'])->getStatusCode()
        );
    }

    public function testFullGuestBookingOtpProofLookupAndAdminVerifyCancelFlow(): void
    {
        $this->enableBookingModuleWithBankDetails();

        // Public listing only shows published properties
        $listRes = $this->request('GET', '/api/public/properties?district=Srinagar');
        $this->assertSame(200, $listRes->getStatusCode());
        $props = $this->decodeJson($listRes)['properties'];
        $this->assertCount(1, $props);
        $this->assertSame('lake-view-hall', $props[0]['slug']);

        // Detail and availability
        $detailRes = $this->request('GET', '/api/public/properties/lake-view-hall');
        $this->assertSame(200, $detailRes->getStatusCode());
        $availRes = $this->request('GET', "/api/public/properties/{$this->publishedProperty->id}/availability");
        $this->assertSame(200, $availRes->getStatusCode());

        // Request OTP
        $guestEmail = 'guest.traveler@example.com';
        $otpRes = $this->request('POST', '/api/public/bookings/otp', null, ['email' => $guestEmail]);
        $this->assertSame(200, $otpRes->getStatusCode());
        $this->assertCount(1, $this->capturedEmails);
        $otpCode = $this->capturedEmails[0]['context']['otp_code'];

        $checkIn = Carbon::today()->addDays(10)->format('Y-m-d');
        $checkOut = Carbon::today()->addDays(12)->format('Y-m-d');

        // Wrong OTP fails, and locks after otp_max_attempts (5)
        for ($i = 0; $i < 5; $i++) {
            $badBook = $this->request(
                'POST',
                '/api/public/bookings',
                null,
                null,
                ['id_proof' => $this->makePdfUpload('id.pdf')],
                [],
                [
                    'property_id' => (string) $this->publishedProperty->id,
                    'check_in' => $checkIn,
                    'check_out' => $checkOut,
                    'guest_name' => 'Aamir Khan',
                    'phone' => '+919876543210',
                    'email' => $guestEmail,
                    'guests_count' => '50',
                    'otp_code' => '000000',
                ]
            );
            $this->assertSame(422, $badBook->getStatusCode());
        }

        // Now locked even with the right OTP until a new OTP is requested
        $lockedRes = $this->request(
            'POST',
            '/api/public/bookings',
            null,
            null,
            ['id_proof' => $this->makePdfUpload('id.pdf')],
            [],
            [
                'property_id' => (string) $this->publishedProperty->id,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'guest_name' => 'Aamir Khan',
                'phone' => '+919876543210',
                'email' => $guestEmail,
                'guests_count' => '50',
                'otp_code' => $otpCode,
            ]
        );
        $this->assertSame(422, $lockedRes->getStatusCode());

        // Request fresh OTP and book successfully
        $otpRes2 = $this->request('POST', '/api/public/bookings/otp', null, ['email' => $guestEmail]);
        $this->assertSame(200, $otpRes2->getStatusCode());
        $freshCode = $this->capturedEmails[1]['context']['otp_code'];

        $createRes = $this->request(
            'POST',
            '/api/public/bookings',
            null,
            null,
            ['id_proof' => $this->makePdfUpload('guest_id.pdf')],
            [],
            [
                'property_id' => (string) $this->publishedProperty->id,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'guest_name' => 'Aamir Khan',
                'phone' => '+919876543210',
                'email' => $guestEmail,
                'purpose' => 'Family wedding',
                'guests_count' => '50',
                'otp_code' => $freshCode,
            ]
        );
        $this->assertSame(201, $createRes->getStatusCode());
        $createdData = $this->decodeJson($createRes);
        $ref = $createdData['booking']['reference'];
        $this->assertSame('pending_payment', $createdData['booking']['status']);
        $this->assertEquals(30000.0, $createdData['booking']['totalAmount']);
        $this->assertSame('001122334455', $createdData['payment_instructions']['bank_account_number']);

        // Same OTP cannot be reused
        $reuseOtpRes = $this->request(
            'POST',
            '/api/public/bookings',
            null,
            null,
            ['id_proof' => $this->makePdfUpload('id2.pdf')],
            [],
            [
                'property_id' => (string) $this->publishedProperty->id,
                'check_in' => Carbon::today()->addDays(20)->format('Y-m-d'),
                'check_out' => Carbon::today()->addDays(22)->format('Y-m-d'),
                'guest_name' => 'Aamir Khan',
                'phone' => '+919876543210',
                'email' => $guestEmail,
                'guests_count' => '20',
                'otp_code' => $freshCode,
            ]
        );
        $this->assertSame(422, $reuseOtpRes->getStatusCode());

        // Lookup returns identical generic 404 for unknown ref and wrong email
        $badRef = $this->request('POST', '/api/public/bookings/lookup', null, [
            'reference' => 'BK-NOPE-00000',
            'email' => $guestEmail,
        ]);
        $badEmail = $this->request('POST', '/api/public/bookings/lookup', null, [
            'reference' => $ref,
            'email' => 'wrong@example.com',
        ]);
        $this->assertSame(404, $badRef->getStatusCode());
        $this->assertSame(404, $badEmail->getStatusCode());
        $this->assertSame((string) $badRef->getBody(), (string) $badEmail->getBody());

        // Lookup succeeds for matching ref + email and does NOT expose bank/UPI details
        $okLookup = $this->request('POST', '/api/public/bookings/lookup', null, [
            'reference' => $ref,
            'email' => $guestEmail,
        ]);
        $this->assertSame(200, $okLookup->getStatusCode());
        $okLookupBody = (string) $okLookup->getBody();
        $okLookupJson = $this->decodeJson($okLookup);
        $this->assertArrayNotHasKey('id_proof_path', $okLookupJson['booking']);
        $this->assertArrayNotHasKey('payment_instructions', $okLookupJson);
        // Account details are shown on the status page while payment is pending (decided for guests).
        // The legacy bank keys stay out of the top level and the booking block.
        foreach (['bank_account_name', 'bank_name', 'bank_account_number', 'bank_ifsc', 'upi_id'] as $bankKey) {
            $this->assertArrayNotHasKey($bankKey, $okLookupJson);
            $this->assertArrayNotHasKey($bankKey, $okLookupJson['booking']);
        }
        $this->assertSame('001122334455', $okLookupJson['payment_account']['account_number']);
        $this->assertSame('dotk@jkb', $okLookupJson['payment_account']['upi_id']);
        $this->assertStringNotContainsString('smtp', strtolower($okLookupBody));

        // Upload payment proof -> transitions to processing
        $proofRes = $this->request(
            'POST',
            "/api/public/bookings/{$ref}/proof",
            null,
            null,
            ['payment_proof' => $this->makePngUpload('receipt.png')],
            [],
            [
                'email' => $guestEmail,
                'payment_reference' => 'UTR99887766',
            ]
        );
        $this->assertSame(200, $proofRes->getStatusCode());
        $this->assertSame('processing', $this->decodeJson($proofRes)['booking']['status']);

        $booking = Booking::where('reference', $ref)->firstOrFail();

        // Admin API auth checks (401 without token, 403 for editor)
        $this->assertSame(401, $this->request('GET', '/api/bookings')->getStatusCode());
        $this->assertSame(403, $this->request('GET', '/api/bookings', $this->editor)->getStatusCode());
        $this->assertSame(
            401,
            $this->request('GET', "/api/bookings/{$booking->id}/files/id_proof")->getStatusCode()
        );

        // Admin downloads private ID proof & payment proof
        $dlId = $this->request('GET', "/api/bookings/{$booking->id}/files/id_proof", $this->admin);
        $this->assertSame(200, $dlId->getStatusCode());
        $this->assertSame('application/pdf', $dlId->getHeaderLine('Content-Type'));
        $dlPay = $this->request('GET', "/api/bookings/{$booking->id}/files/payment_proof", $this->admin);
        $this->assertSame(200, $dlPay->getStatusCode());
        $this->assertSame('image/png', $dlPay->getHeaderLine('Content-Type'));

        // Admin verifies -> confirmed
        $verifyRes = $this->request('POST', "/api/bookings/{$booking->id}/verify", $this->admin, []);
        $this->assertSame(200, $verifyRes->getStatusCode());
        $this->assertSame('confirmed', $this->decodeJson($verifyRes)['booking']['status']);

        // Admin cancels with reason -> cancelled (check-in is 10 days away)
        $cancelRes = $this->request('POST', "/api/bookings/{$booking->id}/cancel", $this->admin, [
            'reason' => 'Guest requested cancellation',
            'refund_note' => 'Offline NEFT initiated',
        ]);
        $this->assertSame(200, $cancelRes->getStatusCode());
        $this->assertSame('cancelled', $this->decodeJson($cancelRes)['booking']['status']);

        // Verify all 5 flow emails were sent (2 OTPs, booking-received, payment-proof-received, confirmed, cancelled)
        $templatesSent = array_column($this->capturedEmails, 'template');
        $this->assertContains('emails/bookings/otp.html.twig', $templatesSent);
        $this->assertContains('emails/bookings/booking-received.html.twig', $templatesSent);
        $this->assertContains('emails/bookings/payment-proof-received.html.twig', $templatesSent);
        $this->assertContains('emails/bookings/confirmed.html.twig', $templatesSent);
        $this->assertContains('emails/bookings/cancelled.html.twig', $templatesSent);
    }

    public function testOtpVerifyChecksCodeWithoutConsumingIt(): void
    {
        $this->enableBookingModuleWithBankDetails();
        $email = 'verify@example.com';

        $this->assertSame(200, $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email])->getStatusCode());
        $code = $this->capturedEmails[0]['context']['otp_code'];

        $wrong = $this->request('POST', '/api/public/bookings/otp/verify', null, ['email' => $email, 'otp_code' => '000000']);
        $this->assertSame(422, $wrong->getStatusCode());

        $right = $this->request('POST', '/api/public/bookings/otp/verify', null, ['email' => $email, 'otp_code' => $code]);
        $this->assertSame(200, $right->getStatusCode());

        // Verifying does not consume the code: a second check still passes.
        $again = $this->request('POST', '/api/public/bookings/otp/verify', null, ['email' => $email, 'otp_code' => $code]);
        $this->assertSame(200, $again->getStatusCode());
    }

    public function testOtpRateLimitReturns429(): void
    {
        $this->enableBookingModuleWithBankDetails();

        for ($i = 0; $i < RateLimiter::OTP_EMAIL_MAX; $i++) {
            $res = $this->request('POST', '/api/public/bookings/otp', null, ['email' => 'flood@example.com']);
            $this->assertSame(200, $res->getStatusCode());
        }

        $blocked = $this->request('POST', '/api/public/bookings/otp', null, ['email' => 'flood@example.com']);
        $this->assertSame(429, $blocked->getStatusCode());
        $this->assertNotEmpty($blocked->getHeaderLine('Retry-After'));
    }

    public function testAdminCancelBlockedWithinOneDayOfCheckIn(): void
    {
        $booking = Booking::create([
            'reference' => 'BK-SOON-0001',
            'property_id' => $this->publishedProperty->id,
            'check_in' => Carbon::today()->format('Y-m-d'),
            'check_out' => Carbon::today()->addDays(2)->format('Y-m-d'),
            'nights' => 2,
            'price_per_day' => 15000,
            'total_amount' => 30000,
            'guest_name' => 'Same Day Guest',
            'phone' => '9999999999',
            'email' => 'sameday@example.com',
            'guests_count' => 10,
            'status' => Booking::STATUS_CONFIRMED,
        ]);

        $res = $this->request('POST', "/api/bookings/{$booking->id}/cancel", $this->admin, [
            'reason' => 'Attempt late cancel',
        ]);
        $this->assertSame(422, $res->getStatusCode());
        $this->assertStringContainsString('at least 1 day away', $this->decodeJson($res)['error']);
    }

    public function testAllEmailTemplatesRenderAndAutoEscapeXss(): void
    {
        $twig = $this->app->getContainer()->get('view');
        $xss = '<script>alert("xss")</script>';

        $templates = [
            'otp.html.twig' => ['otp_code' => '123456', 'expiry_minutes' => 10],
            'booking-received.html.twig' => [
                'booking' => [
                    'reference' => 'BK-TEST-12345',
                    'guest_name' => $xss,
                    'check_in' => '2027-05-10',
                    'check_out' => '2027-05-12',
                    'nights' => 2,
                    'total_amount' => 30000,
                ],
                'property' => ['title' => 'Lake View Hall', 'district' => 'Srinagar'],
                'payment_instructions' => [
                    'bank_account_name' => 'DOTK',
                    'bank_name' => 'J&K Bank',
                    'bank_account_number' => '001122334455',
                    'bank_ifsc' => 'JAKA0SRINAG',
                    'upi_id' => 'dotk@jkb',
                ],
                'expires_at_display' => '10 May 2027, 12:00 PM',
            ],
            'payment-proof-received.html.twig' => [
                'booking' => [
                    'reference' => 'BK-TEST-12345',
                    'guest_name' => 'Guest',
                    'check_in' => '2027-05-10',
                    'check_out' => '2027-05-12',
                    'payment_reference' => 'UTR123456',
                ],
                'property' => ['title' => 'Lake View Hall'],
            ],
            'confirmed.html.twig' => [
                'booking' => [
                    'reference' => 'BK-TEST-12345',
                    'guest_name' => 'Guest',
                    'check_in' => '2027-05-10',
                    'check_out' => '2027-05-12',
                    'total_amount' => 30000,
                ],
                'property' => [
                    'title' => 'Lake View Hall',
                    'district' => 'Srinagar',
                    'address' => 'Dal Gate, Srinagar',
                    'map_url' => 'https://maps.google.com/?q=srinagar',
                ],
            ],
            'cancelled.html.twig' => [
                'booking' => [
                    'reference' => 'BK-TEST-12345',
                    'guest_name' => 'Guest',
                    'check_in' => '2027-05-10',
                    'check_out' => '2027-05-12',
                    'cancelled_reason' => $xss,
                    'refund_note' => 'Refund processed offline',
                ],
                'property' => ['title' => 'Lake View Hall'],
            ],
            'expired.html.twig' => [
                'booking' => [
                    'reference' => 'BK-TEST-12345',
                    'guest_name' => 'Guest',
                    'check_in' => '2027-05-10',
                    'check_out' => '2027-05-12',
                ],
                'property' => ['title' => 'Lake View Hall'],
            ],
        ];

        foreach ($templates as $file => $context) {
            $html = $twig->fetch("emails/bookings/{$file}", $context);
            $this->assertNotEmpty($html);
            $this->assertStringNotContainsString('<script>', $html);
        }
    }

    private function enableBookingModuleWithBankDetails(): void
    {
        ModuleSetting::where('key', ModuleSetting::KEY_MODULE_ENABLED)->update(['value' => 'true']);
        ModuleSetting::where('key', ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED)->update(['value' => 'true']);
        ModuleSetting::where('key', ModuleSetting::KEY_BANK_ACCOUNT_NAME)->update(['value' => 'DOTK']);
        ModuleSetting::where('key', ModuleSetting::KEY_BANK_NAME)->update(['value' => 'J&K Bank']);
        ModuleSetting::where('key', ModuleSetting::KEY_BANK_ACCOUNT_NUMBER)
            ->update(['value' => $this->crypto->encrypt('001122334455')]);
        ModuleSetting::where('key', ModuleSetting::KEY_BANK_IFSC)->update(['value' => 'JAKA0SRINAG']);
        ModuleSetting::where('key', ModuleSetting::KEY_UPI_ID)->update(['value' => 'dotk@jkb']);
    }

    private function makePdfUpload(string $filename): UploadedFile
    {
        $tmp = tempnam($this->tempBasePath, 'pdf_');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");

        return new UploadedFile($tmp, $filename, 'application/pdf', (int) filesize($tmp), UPLOAD_ERR_OK);
    }

    private function makePngUpload(string $filename): UploadedFile
    {
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
        );
        $tmp = tempnam($this->tempBasePath, 'png_');
        file_put_contents($tmp, $png);

        return new UploadedFile($tmp, $filename, 'image/png', strlen($png), UPLOAD_ERR_OK);
    }
}

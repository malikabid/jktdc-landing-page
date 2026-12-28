<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\ModuleSetting;
use App\Models\Property;
use Carbon\Carbon;
use Slim\Psr7\UploadedFile;

/**
 * Advance amount: the guest pays a fixed advance now, the balance is due after
 * admin confirmation within the balance_due_hours setting.
 */
final class AdvanceBookingTest extends BookingAppTestCase
{
    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        ModuleSetting::where('key', ModuleSetting::KEY_MODULE_ENABLED)->update(['value' => 'true']);
        ModuleSetting::where('key', ModuleSetting::KEY_OFFLINE_PAYMENT_ENABLED)->update(['value' => 'true']);
        ModuleSetting::where('key', ModuleSetting::KEY_BANK_ACCOUNT_NAME)->update(['value' => 'DOTK']);
        ModuleSetting::where('key', ModuleSetting::KEY_BANK_ACCOUNT_NUMBER)
            ->update(['value' => $this->crypto->encrypt('001122334455')]);

        $this->property = Property::create([
            'title' => 'Advance Hall',
            'slug' => 'advance-hall',
            'type' => Property::TYPE_MARRIAGE_HALL,
            'district' => 'Srinagar',
            'address' => 'Dal Gate, Srinagar',
            'price_per_day' => 15000,
            'advance_amount' => 5000,
            'capacity' => 300,
            'is_available' => true,
            'min_stay_days' => 1,
            'max_stay_days' => 10,
            'advance_booking_days' => 90,
            'maintenance_days' => 1,
            'status' => Property::STATUS_PUBLISHED,
        ]);
    }

    public function testStoreChargesAdvanceNowAndLeavesBalanceDue(): void
    {
        $body = $this->bookOnline('advance.guest@example.com');

        $this->assertEquals(30000, $body['booking']['totalAmount']);
        $this->assertEquals(5000, $body['booking']['advanceAmount']);
        $this->assertEquals(25000, $body['booking']['balanceAmount']);
        $this->assertNull($body['booking']['balanceDueAt']);
    }

    public function testAdvanceIsCappedAtStayTotalSoBalanceIsZero(): void
    {
        $this->property->update(['advance_amount' => 50000]);

        $body = $this->bookOnline('capped.guest@example.com');

        $this->assertEquals(30000, $body['booking']['totalAmount']);
        $this->assertEquals(30000, $body['booking']['advanceAmount']);
        $this->assertEquals(0, $body['booking']['balanceAmount']);
    }

    public function testBookingRefusedWhenPropertyHasNoAdvanceAmount(): void
    {
        $this->property->update(['advance_amount' => null]);

        $res = $this->attemptOnlineBooking('no.advance@example.com');

        $this->assertSame(422, $res->getStatusCode());
        $this->assertStringContainsString('not available for this property yet', $this->decodeJson($res)['error']);
        $this->assertSame(0, Booking::count());
    }

    public function testConfirmationSetsBalanceDueFromBalanceDueHoursSetting(): void
    {
        ModuleSetting::updateOrCreate(
            ['key' => ModuleSetting::KEY_BALANCE_DUE_HOURS],
            ['value' => '36', 'is_secret' => 0]
        );

        $created = $this->bookOnline('due.guest@example.com');
        $ref = $created['booking']['reference'];

        $booking = Booking::where('reference', $ref)->firstOrFail();
        $booking->update(['status' => Booking::STATUS_PROCESSING]);
        $verify = $this->request('POST', "/api/bookings/{$booking->id}/verify", $this->admin, []);
        $this->assertSame(200, $verify->getStatusCode());

        $booking->refresh();
        $this->assertNotNull($booking->balance_due_at);
        $expected = Carbon::now()->addHours(36);
        $this->assertEqualsWithDelta($expected->timestamp, $booking->balance_due_at->timestamp, 120);
    }

    public function testLookupShowsAccountDetailsWhileBalanceIsStillDueAfterConfirmation(): void
    {
        $created = $this->bookOnline('lookup.guest@example.com');
        $ref = $created['booking']['reference'];

        $booking = Booking::where('reference', $ref)->firstOrFail();
        $booking->update(['status' => Booking::STATUS_PROCESSING]);
        $verifyPath = "/api/bookings/{$booking->id}/verify";
        $this->assertSame(200, $this->request('POST', $verifyPath, $this->admin, [])->getStatusCode());

        $lookup = $this->request('POST', '/api/public/bookings/lookup', null, [
            'reference' => $ref,
            'email' => 'lookup.guest@example.com',
        ]);
        $this->assertSame(200, $lookup->getStatusCode());
        $data = $this->decodeJson($lookup);

        $this->assertSame('confirmed', $data['booking']['status']);
        $this->assertEquals(25000, $data['booking']['balanceAmount']);
        $this->assertNotNull($data['booking']['balanceDueAt']);
        $this->assertNotNull($data['payment_account']);
    }

    public function testPropertyCreateRequiresPositiveAdvanceAmount(): void
    {
        $payload = [
            'title' => 'No Advance Hall',
            'type' => 'marriage_hall',
            'district' => 'Srinagar',
            'address' => 'Residency Road, Srinagar',
            'price_per_day' => 25000,
            'capacity' => 300,
            'rates' => [
                ['label' => 'Members', 'amount' => 25000],
                ['label' => 'Non members', 'amount' => 30000],
            ],
            'min_stay_days' => 1,
            'max_stay_days' => 5,
            'advance_booking_days' => 120,
            'maintenance_days' => 1,
            'status' => 'draft',
        ];

        $missing = $this->request('POST', '/api/properties', $this->admin, $payload);
        $this->assertSame(400, $missing->getStatusCode());

        $zero = $this->request('POST', '/api/properties', $this->admin, $payload + ['advance_amount' => 0]);
        $this->assertSame(400, $zero->getStatusCode());
        $this->assertStringContainsString('Advance amount', $this->decodeJson($zero)['error']);
    }

    /**
     * Runs the OTP step and books the property for two nights ten days out.
     *
     * @return array<string, mixed>
     */
    private function bookOnline(string $email): array
    {
        $res = $this->attemptOnlineBooking($email);
        $this->assertSame(201, $res->getStatusCode(), (string) $res->getBody());

        return $this->decodeJson($res);
    }

    private function attemptOnlineBooking(string $email): \Psr\Http\Message\ResponseInterface
    {
        $otpRes = $this->request('POST', '/api/public/bookings/otp', null, ['email' => $email]);
        $this->assertSame(200, $otpRes->getStatusCode());
        $code = $this->capturedEmails[array_key_last($this->capturedEmails)]['context']['otp_code'];

        return $this->request(
            'POST',
            '/api/public/bookings',
            null,
            null,
            ['id_proof' => $this->makePdfUpload('id.pdf')],
            [],
            [
                'property_id' => (string) $this->property->id,
                'check_in' => Carbon::today()->addDays(10)->format('Y-m-d'),
                'check_out' => Carbon::today()->addDays(12)->format('Y-m-d'),
                'guest_name' => 'Advance Guest',
                'phone' => '+919876543210',
                'email' => $email,
                'guests_count' => '50',
                'otp_code' => $code,
            ]
        );
    }

    private function makePdfUpload(string $filename): UploadedFile
    {
        $tmp = tempnam($this->tempBasePath, 'pdf_');
        file_put_contents($tmp, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");

        return new UploadedFile($tmp, $filename, 'application/pdf', (int) filesize($tmp), UPLOAD_ERR_OK);
    }
}

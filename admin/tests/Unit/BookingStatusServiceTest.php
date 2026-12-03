<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Booking;
use App\Models\BookingEvent;
use App\Services\BookingStatusService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BookingStatusServiceTest extends TestCase
{
    private Capsule $capsule;
    private BookingStatusService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();

        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->create('bookings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('reference', 32)->unique();
            $table->unsignedInteger('property_id');
            $table->date('check_in');
            $table->date('check_out');
            $table->unsignedInteger('nights');
            $table->decimal('price_per_day', 10, 2);
            $table->decimal('total_amount', 12, 2);
            $table->string('guest_name', 255);
            $table->string('phone', 30);
            $table->string('email', 255);
            $table->string('status', 30)->default('pending_payment');
            $table->string('cancelled_reason', 500)->nullable();
            $table->unsignedInteger('cancelled_by')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->text('refund_note')->nullable();
            $table->unsignedInteger('verified_by')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();
        });
        $schema->create('booking_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('booking_id');
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->unsignedInteger('actor_user_id')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $this->service = new BookingStatusService($this->capsule->getConnection());
    }

    public function testValidTransitionsWriteAuditEvents(): void
    {
        $booking = $this->makeBooking('2027-04-10', '2027-04-12');
        $this->assertSame(Booking::STATUS_PENDING_PAYMENT, $booking->status);

        $this->service->transition($booking, Booking::STATUS_PROCESSING, null, 'UTR uploaded');
        $this->service->transition($booking, Booking::STATUS_CONFIRMED, 5, 'Verified');
        $this->service->transition($booking, Booking::STATUS_COMPLETED, null, 'Checkout passed');

        $events = BookingEvent::where('booking_id', $booking->id)->orderBy('id')->get();
        $this->assertCount(4, $events);
        $this->assertNull($events[0]->from_status);
        $this->assertSame(Booking::STATUS_PENDING_PAYMENT, $events[0]->to_status);
        $this->assertSame(Booking::STATUS_PROCESSING, $events[1]->to_status);
        $this->assertSame(Booking::STATUS_CONFIRMED, $events[2]->to_status);
        $this->assertSame(5, $events[2]->actor_user_id);
        $this->assertSame(Booking::STATUS_COMPLETED, $events[3]->to_status);
    }

    public function testIllegalTransitionThrowsWithoutChangingBooking(): void
    {
        $booking = $this->makeBooking('2027-04-10', '2027-04-12');

        try {
            $this->service->transition($booking, Booking::STATUS_CONFIRMED, 1, 'Skip processing');
            $this->fail('Expected illegal transition failure');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Invalid booking status transition', $e->getMessage());
        }

        $booking->refresh();
        $this->assertSame(Booking::STATUS_PENDING_PAYMENT, $booking->status);
        $this->assertSame(1, BookingEvent::where('booking_id', $booking->id)->count());
    }

    public function testCancelRequiresReasonAndAtLeastOneDayBeforeCheckIn(): void
    {
        $today = Carbon::create(2027, 4, 10)->startOfDay();
        $sameDay = $this->makeBooking('2027-04-10', '2027-04-12', 'BK-SAME-DAY');

        try {
            $this->service->transition($sameDay, Booking::STATUS_CANCELLED, 2, '', ['cancelled_reason' => ''], $today);
            $this->fail('Expected missing reason failure');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('reason is required', $e->getMessage());
        }

        try {
            $this->service->transition(
                $sameDay,
                Booking::STATUS_CANCELLED,
                2,
                'Too late',
                ['cancelled_reason' => 'Too late'],
                $today
            );
            $this->fail('Expected 1-day cutoff rejection');
        } catch (DomainException $e) {
            $this->assertStringContainsString('at least 1 day away', $e->getMessage());
        }

        $nextDay = $this->makeBooking('2027-04-11', '2027-04-13', 'BK-NEXT-DAY');
        $this->service->transition(
            $nextDay,
            Booking::STATUS_CANCELLED,
            2,
            'Guest requested',
            ['cancelled_reason' => 'Guest requested', 'refund_note' => 'Refund offline'],
            $today
        );
        $nextDay->refresh();
        $this->assertSame(Booking::STATUS_CANCELLED, $nextDay->status);
        $this->assertSame('Refund offline', $nextDay->refund_note);
    }

    private function makeBooking(string $checkIn, string $checkOut, string $ref = 'BK-TEST-0001'): Booking
    {
        return $this->service->createPendingBooking([
            'reference' => $ref,
            'property_id' => 1,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'nights' => 2,
            'price_per_day' => 5000,
            'total_amount' => 10000,
            'guest_name' => 'Guest',
            'phone' => '9999999999',
            'email' => 'guest@example.com',
        ]);
    }
}

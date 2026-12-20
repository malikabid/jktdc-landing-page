<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Booking;
use App\Models\ModuleSetting;
use App\Models\Property;
use App\Models\PropertyBlackout;
use App\Services\AvailabilityService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AvailabilityServiceTest extends TestCase
{
    private Capsule $capsule;
    private AvailabilityService $service;
    private Property $property;
    private Carbon $today;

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
        $schema->create('module_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 100)->unique();
            $table->text('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
        $schema->create('properties', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title', 255);
            $table->string('slug', 255)->unique();
            $table->string('type', 50);
            $table->string('district', 100);
            $table->text('address');
            $table->decimal('price_per_day', 10, 2);
            $table->unsignedInteger('capacity')->default(100);
            $table->boolean('is_available')->default(true);
            $table->string('unavailable_reason', 500)->nullable();
            $table->unsignedInteger('min_stay_days')->default(2);
            $table->unsignedInteger('max_stay_days')->default(7);
            $table->unsignedInteger('advance_booking_days')->default(60);
            $table->unsignedInteger('maintenance_days')->default(1);
            $table->string('status', 30)->default('published');
            $table->timestamps();
        });
        $schema->create('property_blackouts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('property_id');
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 500);
            $table->timestamps();
        });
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
            $table->unsignedInteger('guests_count')->default(1);
            $table->string('status', 30);
            $table->boolean('is_test')->default(false);
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
        });

        ModuleSetting::create([
            'key' => ModuleSetting::KEY_GUEST_MIN_LEAD_DAYS,
            'value' => '3',
            'is_secret' => false,
        ]);

        $this->property = Property::create([
            'title' => 'Nishat Hall',
            'slug' => 'nishat-hall',
            'type' => Property::TYPE_MARRIAGE_HALL,
            'district' => 'Srinagar',
            'address' => 'Nishat, Srinagar',
            'price_per_day' => 10000,
            'capacity' => 200,
            'is_available' => true,
            'min_stay_days' => 2,
            'max_stay_days' => 7,
            'advance_booking_days' => 60,
            'maintenance_days' => 1,
            'status' => Property::STATUS_PUBLISHED,
        ]);

        $this->service = new AvailabilityService();
        $this->today = Carbon::create(2027, 3, 1)->startOfDay();
    }

    public function testAllowsValidDateRange(): void
    {
        $res = $this->service->assertBookable($this->property, '2027-03-10', '2027-03-13', 50, $this->today);
        $this->assertSame(3, $res['nights']);
    }

    public function testEnforcesLeadDaysAndAdvanceWindow(): void
    {
        // Today is 2027-03-01, lead=3 -> check-ins before 2027-03-04 rejected
        try {
            $this->service->assertBookable($this->property, '2027-03-01', '2027-03-03', 10, $this->today);
            $this->fail('Expected lead days rejection');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('at least 3 day(s)', $e->getMessage());
        }

        // Advance window is 60 days -> 2027-05-05 rejected
        $this->expectException(InvalidArgumentException::class);
        $this->service->assertBookable($this->property, '2027-05-05', '2027-05-07', 10, $this->today);
    }

    public function testEnforcesMinAndMaxStay(): void
    {
        try {
            $this->service->assertBookable($this->property, '2027-03-10', '2027-03-11', 10, $this->today);
            $this->fail('Expected min stay rejection');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Minimum stay', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->service->assertBookable($this->property, '2027-03-10', '2027-03-20', 10, $this->today);
    }

    public function testBlackoutBlocksOverlappingNightsButAllowsCheckOutOnStartDate(): void
    {
        PropertyBlackout::create([
            'property_id' => $this->property->id,
            'start_date' => '2027-03-15',
            'end_date' => '2027-03-16',
            'reason' => 'Maintenance',
        ]);

        // Checking out on 2027-03-15 occupies nights 13, 14 -> allowed
        $ok = $this->service->assertBookable($this->property, '2027-03-13', '2027-03-15', 10, $this->today);
        $this->assertSame(2, $ok['nights']);

        // Checking in on 2027-03-16 overlaps blackout -> blocked
        $this->expectException(DomainException::class);
        $this->service->assertBookable($this->property, '2027-03-16', '2027-03-18', 10, $this->today);
    }

    public function testMaintenanceBufferBlocksAdjacentCheckInAndCheckOut(): void
    {
        Booking::create([
            'reference' => 'BK-EXIST-0001',
            'property_id' => $this->property->id,
            'check_in' => '2027-03-10',
            'check_out' => '2027-03-12',
            'nights' => 2,
            'price_per_day' => 10000,
            'total_amount' => 20000,
            'guest_name' => 'Guest A',
            'phone' => '9999999999',
            'email' => 'a@example.com',
            'guests_count' => 10,
            'status' => Booking::STATUS_CONFIRMED,
        ]);

        // Maintenance = 1 -> 2027-03-12 is maintenance day, so check-in on 2027-03-12 fails
        try {
            $this->service->assertBookable($this->property, '2027-03-12', '2027-03-14', 10, $this->today);
            $this->fail('Expected maintenance buffer conflict after existing checkout');
        } catch (DomainException $e) {
            $this->assertSame(409, $e->getCode());
        }

        // Check-in on 2027-03-13 succeeds
        $okAfter = $this->service->assertBookable($this->property, '2027-03-13', '2027-03-15', 10, $this->today);
        $this->assertSame(2, $okAfter['nights']);

        // New booking checking out on 2027-03-10 leaves 0 maintenance days before existing check-in 2027-03-10 -> fails
        try {
            $this->service->assertBookable($this->property, '2027-03-08', '2027-03-10', 10, $this->today);
            $this->fail('Expected maintenance buffer conflict before existing check-in');
        } catch (DomainException $e) {
            $this->assertSame(409, $e->getCode());
        }

        // Checking out on 2027-03-09 leaves 2027-03-09 as maintenance day -> succeeds
        $okBefore = $this->service->assertBookable($this->property, '2027-03-07', '2027-03-09', 10, $this->today);
        $this->assertSame(2, $okBefore['nights']);
    }

    public function testCompletedBookingReleasesStayButKeepsMaintenanceBuffer(): void
    {
        Booking::create([
            'reference' => 'BK-COMP-0001',
            'property_id' => $this->property->id,
            'check_in' => '2027-03-01',
            'check_out' => '2027-03-03',
            'nights' => 2,
            'price_per_day' => 10000,
            'total_amount' => 20000,
            'guest_name' => 'Guest B',
            'phone' => '9999999999',
            'email' => 'b@example.com',
            'guests_count' => 10,
            'status' => Booking::STATUS_COMPLETED,
        ]);

        // 2027-03-03 is maintenance day for completed booking -> blocked
        $this->expectException(DomainException::class);
        // Booking date is relative to an earlier "today" so the 3-day lead rule does not mask the buffer check
        $earlier = Carbon::create(2027, 2, 20)->startOfDay();
        $this->service->assertBookable($this->property, '2027-03-03', '2027-03-05', 10, $earlier);
    }

    public function testLapsedPendingHoldDoesNotBlockDatesButActiveHoldDoes(): void
    {
        // Lapsed hold: expires_at is in the past, cron has not run yet.
        Booking::create([
            'reference' => 'BK-LAPS-0001',
            'property_id' => $this->property->id,
            'check_in' => '2027-03-10',
            'check_out' => '2027-03-12',
            'nights' => 2,
            'price_per_day' => 10000,
            'total_amount' => 20000,
            'guest_name' => 'Guest L',
            'phone' => '9999999999',
            'email' => 'l@example.com',
            'guests_count' => 10,
            'status' => Booking::STATUS_PENDING_PAYMENT,
            'expires_at' => Carbon::now()->subHour(),
        ]);

        $res = $this->service->assertBookable($this->property, '2027-03-10', '2027-03-12', 10, $this->today);
        $this->assertSame(2, $res['nights']);

        // Active hold on the same dates: expires_at is in the future, so it blocks.
        Booking::create([
            'reference' => 'BK-ACTV-0001',
            'property_id' => $this->property->id,
            'check_in' => '2027-03-20',
            'check_out' => '2027-03-22',
            'nights' => 2,
            'price_per_day' => 10000,
            'total_amount' => 20000,
            'guest_name' => 'Guest M',
            'phone' => '9999999999',
            'email' => 'm@example.com',
            'guests_count' => 10,
            'status' => Booking::STATUS_PENDING_PAYMENT,
            'expires_at' => Carbon::now()->addHour(),
        ]);

        $this->expectException(DomainException::class);
        $this->service->assertBookable($this->property, '2027-03-20', '2027-03-22', 10, $this->today);
    }

    public function testCancelledAndExpiredBookingsReleaseDates(): void
    {
        Booking::create([
            'reference' => 'BK-CANC-0001',
            'property_id' => $this->property->id,
            'check_in' => '2027-03-10',
            'check_out' => '2027-03-12',
            'nights' => 2,
            'price_per_day' => 10000,
            'total_amount' => 20000,
            'guest_name' => 'Guest C',
            'phone' => '9999999999',
            'email' => 'c@example.com',
            'guests_count' => 10,
            'status' => Booking::STATUS_CANCELLED,
        ]);

        Booking::create([
            'reference' => 'BK-EXP-0001',
            'property_id' => $this->property->id,
            'check_in' => '2027-03-14',
            'check_out' => '2027-03-16',
            'nights' => 2,
            'price_per_day' => 10000,
            'total_amount' => 20000,
            'guest_name' => 'Guest D',
            'phone' => '9999999999',
            'email' => 'd@example.com',
            'guests_count' => 10,
            'status' => Booking::STATUS_EXPIRED,
        ]);

        $res = $this->service->assertBookable($this->property, '2027-03-10', '2027-03-16', 10, $this->today);
        $this->assertSame(6, $res['nights']);
    }
}

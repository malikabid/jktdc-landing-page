<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Commands\ExpireBookingsCommand;
use App\Models\Booking;
use App\Models\BookingEvent;
use App\Models\BookingOtp;
use App\Models\ModuleSetting;
use App\Models\Property;
use App\Services\BookingStatusService;
use App\Services\Mailer;
use App\Services\PrivateStorage;
use App\Services\RateLimiter;
use Carbon\Carbon;
use Monolog\Handler\NullHandler;
use Monolog\Logger;

class ExpireBookingsCommandTest extends BookingAppTestCase
{
    public function testTransitionsRetentionBoundariesFallbackAndIdempotency(): void
    {
        $now = Carbon::create(2026, 6, 15, 10, 0, 0, 'UTC');
        $today = $now->copy()->startOfDay();

        $property = $this->createProperty('cron-hut', 'Cron Test Hut', 'Srinagar', 'Boulevard Road, Srinagar');
        [$storage, $mailer, $statusService, $rateLimiter, $logger] = $this->commandDependencies();

        $makeFile = $this->fileCreator($storage);

        $expiredPendingIdFile = $makeFile('documents/expired-pending.pdf');

        // Rule 1 & Rule 3 boundaries (completed; check_out anchor; ID 30d, payment 90d)
        $comp29Id = $makeFile('documents/comp-29-id.pdf');
        $comp29Pay = $makeFile('payments/comp-29-pay.png');
        $comp30Id = $makeFile('documents/comp-30-id.pdf');
        $comp30Pay = $makeFile('payments/comp-30-pay.png');
        $comp89Pay = $makeFile('payments/comp-89-pay.png');
        $comp90Id = $makeFile('documents/comp-90-id.pdf');
        $comp90Pay = $makeFile('payments/comp-90-pay.png');

        // Rule 2 & Rule 3 boundaries (cancelled & expired; status transition anchor; ID 15d, payment 90d)
        $canc14Id = $makeFile('documents/canc-14-id.pdf');
        $canc14Pay = $makeFile('payments/canc-14-pay.png');
        $cancEarlySecId = $makeFile('documents/canc-early-sec-id.pdf');
        $canc15Id = $makeFile('documents/canc-15-id.pdf');
        $canc15Pay = $makeFile('payments/canc-15-pay.png');
        $expFallback15Id = $makeFile('documents/exp-fallback-15-id.pdf');
        $expFallback15Pay = $makeFile('payments/exp-fallback-15-pay.png');
        $canc89Pay = $makeFile('payments/canc-89-pay.png');
        $canc90Id = $makeFile('documents/canc-90-id.pdf');
        $canc90Pay = $makeFile('payments/canc-90-pay.png');
        $exp90Pay = $makeFile('payments/exp-90-pay.png');

        // Status transitions: pending_payment & confirmed
        $pendingExpired = $this->makeBooking($property, [
            'reference' => 'DOTK-CRON-001',
            'status' => Booking::STATUS_PENDING_PAYMENT,
            'check_in' => $today->copy()->addDays(10)->format('Y-m-d'),
            'check_out' => $today->copy()->addDays(12)->format('Y-m-d'),
            'expires_at' => $now->copy()->subMinutes(5),
            'id_proof_path' => $expiredPendingIdFile,
        ]);

        $pendingActive = $this->makeBooking($property, [
            'reference' => 'DOTK-CRON-002',
            'status' => Booking::STATUS_PENDING_PAYMENT,
            'check_in' => $today->copy()->addDays(14)->format('Y-m-d'),
            'check_out' => $today->copy()->addDays(16)->format('Y-m-d'),
            'expires_at' => $now->copy()->addHours(12),
        ]);

        $processing = $this->makeBooking($property, [
            'reference' => 'DOTK-CRON-003',
            'status' => Booking::STATUS_PROCESSING,
            'check_in' => $today->copy()->addDays(20)->format('Y-m-d'),
            'check_out' => $today->copy()->addDays(22)->format('Y-m-d'),
            'expires_at' => $now->copy()->subHours(10),
        ]);

        $confirmedPast = $this->makeBooking($property, [
            'reference' => 'DOTK-CRON-004',
            'status' => Booking::STATUS_CONFIRMED,
            'check_in' => $today->copy()->subDays(3)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(1)->format('Y-m-d'),
        ]);

        $confirmedToday = $this->makeBooking($property, [
            'reference' => 'DOTK-CRON-005',
            'status' => Booking::STATUS_CONFIRMED,
            'check_in' => $today->copy()->subDays(2)->format('Y-m-d'),
            'check_out' => $today->format('Y-m-d'),
        ]);

        // Completed retention boundaries (Rule 1: ID 30d; Rule 3: Payment 90d)
        $completed29 = $this->makeBooking($property, [
            'reference' => 'DOTK-COMP-29',
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(31)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(29)->format('Y-m-d'),
            'id_proof_path' => $comp29Id,
            'payment_proof_path' => $comp29Pay,
        ]);

        $completed30 = $this->makeBooking($property, [
            'reference' => 'DOTK-COMP-30',
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(32)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(30)->format('Y-m-d'),
            'id_proof_path' => $comp30Id,
            'payment_proof_path' => $comp30Pay,
        ]);

        $completed89 = $this->makeBooking($property, [
            'reference' => 'DOTK-COMP-89',
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(91)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(89)->format('Y-m-d'),
            'payment_proof_path' => $comp89Pay,
        ]);

        $completed90 = $this->makeBooking($property, [
            'reference' => 'DOTK-COMP-90',
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(92)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(90)->format('Y-m-d'),
            'id_proof_path' => $comp90Id,
            'payment_proof_path' => $comp90Pay,
        ]);

        // Cancelled & expired retention boundaries (Rule 2: ID 15d; Rule 3: Payment 90d)
        $cancelled14 = $this->makeBooking($property, [
            'reference' => 'DOTK-CANC-14',
            'status' => Booking::STATUS_CANCELLED,
            'id_proof_path' => $canc14Id,
            'payment_proof_path' => $canc14Pay,
            'cancelled_at' => $now->copy()->subDays(14),
        ]);
        $this->addStatusEvent(
            $cancelled14,
            Booking::STATUS_PENDING_PAYMENT,
            Booking::STATUS_CANCELLED,
            $now->copy()->subDays(14)
        );

        // 5 minutes short of 15 days -> must NOT delete ID early
        $cancelledEarlySec = $this->makeBooking($property, [
            'reference' => 'DOTK-CANC-EARLY',
            'status' => Booking::STATUS_CANCELLED,
            'id_proof_path' => $cancEarlySecId,
            'cancelled_at' => $now->copy()->subDays(15)->addMinutes(5),
        ]);
        $this->addStatusEvent(
            $cancelledEarlySec,
            Booking::STATUS_PENDING_PAYMENT,
            Booking::STATUS_CANCELLED,
            $now->copy()->subDays(15)->addMinutes(5)
        );

        // Exactly 15 days since cancelled event -> ID deleted, payment (90d) kept
        $cancelled15 = $this->makeBooking($property, [
            'reference' => 'DOTK-CANC-15',
            'status' => Booking::STATUS_CANCELLED,
            'id_proof_path' => $canc15Id,
            'payment_proof_path' => $canc15Pay,
            'cancelled_at' => $now->copy()->subDays(15),
        ]);
        $this->addStatusEvent(
            $cancelled15,
            Booking::STATUS_PROCESSING,
            Booking::STATUS_CANCELLED,
            $now->copy()->subDays(15)
        );

        // Expired with NO booking_events row -> falls back to updated_at (15 days ago)
        $expiredFallback15 = $this->makeBooking($property, [
            'reference' => 'DOTK-EXP-FALLBACK-15',
            'status' => Booking::STATUS_EXPIRED,
            'id_proof_path' => $expFallback15Id,
            'payment_proof_path' => $expFallback15Pay,
        ]);
        $this->forceUpdatedAt($expiredFallback15, $now->copy()->subDays(15));

        // Cancelled 89 days ago -> payment kept
        $cancelled89 = $this->makeBooking($property, [
            'reference' => 'DOTK-CANC-89',
            'status' => Booking::STATUS_CANCELLED,
            'payment_proof_path' => $canc89Pay,
        ]);
        $this->addStatusEvent(
            $cancelled89,
            Booking::STATUS_CONFIRMED,
            Booking::STATUS_CANCELLED,
            $now->copy()->subDays(89)
        );

        // Cancelled 90 days ago -> ID and payment both deleted
        $cancelled90 = $this->makeBooking($property, [
            'reference' => 'DOTK-CANC-90',
            'status' => Booking::STATUS_CANCELLED,
            'id_proof_path' => $canc90Id,
            'payment_proof_path' => $canc90Pay,
        ]);
        $this->addStatusEvent(
            $cancelled90,
            Booking::STATUS_CONFIRMED,
            Booking::STATUS_CANCELLED,
            $now->copy()->subDays(90)
        );

        // Expired 90 days ago (via updated_at fallback) -> payment deleted
        $expired90 = $this->makeBooking($property, [
            'reference' => 'DOTK-EXP-90',
            'status' => Booking::STATUS_EXPIRED,
            'payment_proof_path' => $exp90Pay,
        ]);
        $this->forceUpdatedAt($expired90, $now->copy()->subDays(90));

        // Seed rate limits & OTPs for housekeeping verification
        $conn = $this->capsule->getConnection();
        $conn->table('rate_limits')->insert([
            [
                'key' => 'old_bucket',
                'window_start' => $now->timestamp - 90000,
                'hits' => 3,
            ],
            [
                'key' => 'fresh_bucket',
                'window_start' => $now->timestamp - 1200,
                'hits' => 2,
            ],
        ]);

        BookingOtp::create([
            'email' => 'old@example.com',
            'code_hash' => hash('sha256', '123456'),
            'attempts' => 0,
            'expires_at' => $now->copy()->subDays(8),
            'ip' => '127.0.0.1',
            'created_at' => $now->copy()->subDays(8),
        ]);
        BookingOtp::create([
            'email' => 'recent@example.com',
            'code_hash' => hash('sha256', '654321'),
            'attempts' => 0,
            'expires_at' => $now->copy()->subDays(2),
            'ip' => '127.0.0.1',
            'created_at' => $now->copy()->subDays(2),
        ]);

        $command = new ExpireBookingsCommand($conn, $storage, $mailer, $logger, $statusService, $rateLimiter);
        $firstSummary = $command->run($now);

        // Expected ID deletions: comp30Id, comp90Id, canc15Id, expFallback15Id, canc90Id = 5
        // Expected Payment deletions: comp90Pay, canc90Pay, exp90Pay = 3
        $this->assertSame([
            'expired_count' => 1,
            'completed_count' => 1,
            'id_proofs_deleted' => 5,
            'payment_proofs_deleted' => 3,
            'rate_limits_pruned' => 1,
            'otps_pruned' => 1,
        ], $firstSummary);

        // Status transitions
        $this->assertSame(Booking::STATUS_EXPIRED, $pendingExpired->fresh()->status);
        $this->assertSame(Booking::STATUS_PENDING_PAYMENT, $pendingActive->fresh()->status);
        $this->assertSame(Booking::STATUS_PROCESSING, $processing->fresh()->status);
        $this->assertSame(Booking::STATUS_COMPLETED, $confirmedPast->fresh()->status);
        $this->assertSame(Booking::STATUS_CONFIRMED, $confirmedToday->fresh()->status);

        // Audit events & expiry notification
        $this->assertNotNull(
            BookingEvent::where('booking_id', $pendingExpired->id)
                ->where('to_status', Booking::STATUS_EXPIRED)
                ->first()
        );
        $this->assertNotNull(
            BookingEvent::where('booking_id', $confirmedPast->id)
                ->where('to_status', Booking::STATUS_COMPLETED)
                ->first()
        );
        $this->assertCount(1, $this->capturedEmails);
        $this->assertSame('emails/bookings/expired.html.twig', $this->capturedEmails[0]['template']);

        // Rule 1 & Rule 3 checks on completed bookings (rows always kept)
        $this->assertNull($completed29->fresh()->id_proof_deleted_at);
        $this->assertNull($completed29->fresh()->payment_proof_deleted_at);
        $this->assertNotNull($storage->resolvePath($comp29Id));
        $this->assertNotNull($storage->resolvePath($comp29Pay));

        $this->assertNotNull($completed30->fresh()->id_proof_deleted_at);
        $this->assertNull($completed30->fresh()->payment_proof_deleted_at);
        $this->assertNull($storage->resolvePath($comp30Id));
        $this->assertNotNull($storage->resolvePath($comp30Pay));

        $this->assertNull($completed89->fresh()->payment_proof_deleted_at);
        $this->assertNotNull($storage->resolvePath($comp89Pay));

        $this->assertNotNull($completed90->fresh()->id_proof_deleted_at);
        $this->assertNotNull($completed90->fresh()->payment_proof_deleted_at);
        $this->assertNull($storage->resolvePath($comp90Id));
        $this->assertNull($storage->resolvePath($comp90Pay));

        // Rule 2 & Rule 3 checks on cancelled & expired bookings
        $this->assertNull($cancelled14->fresh()->id_proof_deleted_at);
        $this->assertNull($cancelled14->fresh()->payment_proof_deleted_at);
        $this->assertNotNull($storage->resolvePath($canc14Id));
        $this->assertNotNull($storage->resolvePath($canc14Pay));

        $this->assertNull($cancelledEarlySec->fresh()->id_proof_deleted_at);
        $this->assertNotNull($storage->resolvePath($cancEarlySecId));

        $this->assertNotNull($cancelled15->fresh()->id_proof_deleted_at);
        $this->assertNull($cancelled15->fresh()->payment_proof_deleted_at);
        $this->assertNull($storage->resolvePath($canc15Id));
        $this->assertNotNull($storage->resolvePath($canc15Pay));

        $expiredFallback15Fresh = $expiredFallback15->fresh();
        $this->assertNotNull($expiredFallback15Fresh->id_proof_deleted_at);
        $this->assertNull($expiredFallback15Fresh->payment_proof_deleted_at);
        $this->assertSame(
            $now->copy()->subDays(15)->format('Y-m-d H:i:s'),
            $expiredFallback15Fresh->updated_at->format('Y-m-d H:i:s')
        );
        $this->assertNull($storage->resolvePath($expFallback15Id));
        $this->assertNotNull($storage->resolvePath($expFallback15Pay));

        $this->assertNull($cancelled89->fresh()->payment_proof_deleted_at);
        $this->assertNotNull($storage->resolvePath($canc89Pay));

        $this->assertNotNull($cancelled90->fresh()->id_proof_deleted_at);
        $this->assertNotNull($cancelled90->fresh()->payment_proof_deleted_at);
        $this->assertNull($storage->resolvePath($canc90Id));
        $this->assertNull($storage->resolvePath($canc90Pay));

        $this->assertNotNull($expired90->fresh()->payment_proof_deleted_at);
        $this->assertNull($storage->resolvePath($exp90Pay));

        // Newly expired hold keeps its ID file until retention elapses
        $this->assertNull($pendingExpired->fresh()->id_proof_deleted_at);
        $this->assertNotNull($storage->resolvePath($expiredPendingIdFile));

        // Housekeeping verification
        $this->assertSame(1, $conn->table('rate_limits')->count());
        $this->assertSame(1, BookingOtp::count());

        // Second run must be a full no-op (idempotent)
        $secondSummary = $command->run($now->copy()->addMinutes(1));
        $this->assertSame([
            'expired_count' => 0,
            'completed_count' => 0,
            'id_proofs_deleted' => 0,
            'payment_proofs_deleted' => 0,
            'rate_limits_pruned' => 0,
            'otps_pruned' => 0,
        ], $secondSummary);
        $this->assertCount(1, $this->capturedEmails);
    }

    public function testCustomRetentionSettingsTakeEffectAcrossAllThreeRules(): void
    {
        ModuleSetting::updateOrCreate(
            ['key' => ModuleSetting::KEY_ID_PROOF_RETENTION_DAYS],
            ['value' => '7']
        );
        ModuleSetting::updateOrCreate(
            ['key' => ModuleSetting::KEY_CANCELLED_EXPIRED_ID_RETENTION_DAYS],
            ['value' => '3']
        );
        ModuleSetting::updateOrCreate(
            ['key' => ModuleSetting::KEY_PAYMENT_PROOF_RETENTION_DAYS],
            ['value' => '10']
        );

        $now = Carbon::create(2026, 6, 15, 10, 0, 0, 'UTC');
        $today = $now->copy()->startOfDay();

        $property = $this->createProperty('retention-hut', 'Retention Hut', 'Gulmarg', 'Gondola Road, Gulmarg');
        [$storage, $mailer, $statusService, $rateLimiter, $logger] = $this->commandDependencies();
        $makeFile = $this->fileCreator($storage);

        $comp6Id = $makeFile('documents/cust-comp6.pdf');
        $comp7Id = $makeFile('documents/cust-comp7.pdf');
        $comp9Pay = $makeFile('payments/cust-comp9.png');
        $comp10Pay = $makeFile('payments/cust-comp10.png');
        $canc2Id = $makeFile('documents/cust-canc2.pdf');
        $canc3Id = $makeFile('documents/cust-canc3.pdf');
        $exp9Pay = $makeFile('payments/cust-exp9.png');
        $exp10Pay = $makeFile('payments/cust-exp10.png');

        $bComp6 = $this->makeBooking($property, [
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(8)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(6)->format('Y-m-d'),
            'id_proof_path' => $comp6Id,
        ]);
        $bComp7 = $this->makeBooking($property, [
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(9)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(7)->format('Y-m-d'),
            'id_proof_path' => $comp7Id,
        ]);
        $bComp9Pay = $this->makeBooking($property, [
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(11)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(9)->format('Y-m-d'),
            'payment_proof_path' => $comp9Pay,
        ]);
        $bComp10Pay = $this->makeBooking($property, [
            'status' => Booking::STATUS_COMPLETED,
            'check_in' => $today->copy()->subDays(12)->format('Y-m-d'),
            'check_out' => $today->copy()->subDays(10)->format('Y-m-d'),
            'payment_proof_path' => $comp10Pay,
        ]);

        $bCanc2 = $this->makeBooking($property, [
            'status' => Booking::STATUS_CANCELLED,
            'id_proof_path' => $canc2Id,
        ]);
        $this->addStatusEvent(
            $bCanc2,
            Booking::STATUS_PENDING_PAYMENT,
            Booking::STATUS_CANCELLED,
            $now->copy()->subDays(2)
        );

        $bCanc3 = $this->makeBooking($property, [
            'status' => Booking::STATUS_CANCELLED,
            'id_proof_path' => $canc3Id,
        ]);
        $this->addStatusEvent(
            $bCanc3,
            Booking::STATUS_PENDING_PAYMENT,
            Booking::STATUS_CANCELLED,
            $now->copy()->subDays(3)
        );

        $bExp9Pay = $this->makeBooking($property, [
            'status' => Booking::STATUS_EXPIRED,
            'payment_proof_path' => $exp9Pay,
        ]);
        $this->addStatusEvent(
            $bExp9Pay,
            Booking::STATUS_PENDING_PAYMENT,
            Booking::STATUS_EXPIRED,
            $now->copy()->subDays(9)
        );

        $bExp10Pay = $this->makeBooking($property, [
            'status' => Booking::STATUS_EXPIRED,
            'payment_proof_path' => $exp10Pay,
        ]);
        $this->addStatusEvent(
            $bExp10Pay,
            Booking::STATUS_PENDING_PAYMENT,
            Booking::STATUS_EXPIRED,
            $now->copy()->subDays(10)
        );

        $command = new ExpireBookingsCommand(
            $this->capsule->getConnection(),
            $storage,
            $mailer,
            $logger,
            $statusService,
            $rateLimiter
        );

        $summary = $command->run($now);

        $this->assertSame(2, $summary['id_proofs_deleted']);
        $this->assertSame(2, $summary['payment_proofs_deleted']);

        $this->assertNull($bComp6->fresh()->id_proof_deleted_at);
        $this->assertNotNull($bComp7->fresh()->id_proof_deleted_at);
        $this->assertNull($bComp9Pay->fresh()->payment_proof_deleted_at);
        $this->assertNotNull($bComp10Pay->fresh()->payment_proof_deleted_at);

        $this->assertNull($bCanc2->fresh()->id_proof_deleted_at);
        $this->assertNotNull($bCanc3->fresh()->id_proof_deleted_at);
        $this->assertNull($bExp9Pay->fresh()->payment_proof_deleted_at);
        $this->assertNotNull($bExp10Pay->fresh()->payment_proof_deleted_at);
    }

    /**
     * @return array{0: PrivateStorage, 1: Mailer, 2: BookingStatusService, 3: RateLimiter, 4: Logger}
     */
    private function commandDependencies(): array
    {
        $container = $this->app->getContainer();
        $logger = new Logger('cron-test');
        $logger->pushHandler(new NullHandler());

        return [
            $container->get(PrivateStorage::class),
            $container->get(Mailer::class),
            $container->get(BookingStatusService::class),
            $container->get(RateLimiter::class),
            $logger,
        ];
    }

    private function fileCreator(PrivateStorage $storage): \Closure
    {
        $baseDir = $storage->getBaseDir();
        if (!is_dir($baseDir . '/documents')) {
            mkdir($baseDir . '/documents', 0755, true);
        }
        if (!is_dir($baseDir . '/payments')) {
            mkdir($baseDir . '/payments', 0755, true);
        }

        return static function (string $relPath) use ($baseDir): string {
            file_put_contents($baseDir . '/' . $relPath, 'fixture-content-' . $relPath);
            return $relPath;
        };
    }

    private function createProperty(string $slug, string $title, string $district, string $address): Property
    {
        return Property::create([
            'slug' => $slug,
            'title' => $title,
            'district' => $district,
            'address' => $address,
            'type' => 'tourist_hut',
            'price_per_day' => 2500.00,
            'max_guests' => 4,
            'amenities' => ['Wi-Fi'],
            'status' => 'published',
            'created_by' => $this->admin->id,
        ]);
    }

    private function makeBooking(Property $property, array $overrides): Booking
    {
        return Booking::create(array_merge([
            'reference' => 'DOTK-' . bin2hex(random_bytes(3)),
            'property_id' => $property->id,
            'check_in' => '2026-06-20',
            'check_out' => '2026-06-22',
            'nights' => 2,
            'price_per_day' => 2500.00,
            'total_amount' => 5000.00,
            'guest_name' => 'Asha Lone',
            'phone' => '+919876543210',
            'email' => 'asha@example.com',
            'purpose' => 'Family visit',
            'guests_count' => 2,
            'status' => Booking::STATUS_PENDING_PAYMENT,
        ], $overrides));
    }

    private function addStatusEvent(Booking $booking, ?string $fromStatus, string $toStatus, Carbon $at): void
    {
        BookingEvent::create([
            'booking_id' => $booking->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'actor_user_id' => null,
            'note' => 'Fixture transition',
            'created_at' => $at,
        ]);
    }

    private function forceUpdatedAt(Booking $booking, Carbon $at): void
    {
        $this->capsule->getConnection()
            ->table('bookings')
            ->where('id', $booking->id)
            ->update(['updated_at' => $at->format('Y-m-d H:i:s')]);
    }
}

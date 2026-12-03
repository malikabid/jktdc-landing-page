<?php

declare(strict_types=1);

namespace App\Commands;

use App\Models\Booking;
use App\Models\BookingOtp;
use App\Models\ModuleSetting;
use App\Services\BookingStatusService;
use App\Services\Mailer;
use App\Services\PrivateStorage;
use App\Services\RateLimiter;
use App\Services\SettingsCrypto;
use Carbon\Carbon;
use Dotenv\Dotenv;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use RuntimeException;
use Slim\Views\Twig;
use Throwable;

class ExpireBookingsCommand
{
    private ConnectionInterface $db;
    private PrivateStorage $storage;
    private Mailer $mailer;
    private Logger $logger;
    private BookingStatusService $statusService;
    private RateLimiter $rateLimiter;

    public function __construct(
        ?ConnectionInterface $db = null,
        ?PrivateStorage $storage = null,
        ?Mailer $mailer = null,
        ?Logger $logger = null,
        ?BookingStatusService $statusService = null,
        ?RateLimiter $rateLimiter = null
    ) {
        if ($logger === null) {
            $logPath = __DIR__ . '/../../storage/logs/booking-cron.log';
            $logger = new Logger('BookingCron');
            $logger->pushHandler(new StreamHandler($logPath, Logger::INFO));
        }
        $this->logger = $logger;

        if ($db === null) {
            $db = $this->initializeDatabase();
        }
        $this->db = $db;

        $this->storage = $storage ?? new PrivateStorage();
        $this->statusService = $statusService ?? new BookingStatusService($this->db);
        $this->rateLimiter = $rateLimiter ?? new RateLimiter($this->db);

        if ($mailer === null) {
            $crypto = new SettingsCrypto($_ENV['APP_SETTINGS_KEY'] ?? '');
            $twig = Twig::create(__DIR__ . '/../../templates', ['cache' => false]);
            $mailer = new Mailer($crypto, $this->logger, $twig, $_ENV['APP_ENV'] ?? 'production');
        }
        $this->mailer = $mailer;
    }

    /**
     * Run expiry, completion, retention deletion, and housekeeping.
     * Safe to run repeatedly (idempotent).
     *
     * @return array{
     *   expired_count: int,
     *   completed_count: int,
     *   id_proofs_deleted: int,
     *   payment_proofs_deleted: int,
     *   rate_limits_pruned: int,
     *   otps_pruned: int
     * }
     */
    public function run(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now())->copy();
        $today = $now->copy()->startOfDay();
        $todayStr = $today->format('Y-m-d');

        $this->logger->info('Booking maintenance run started', ['at' => $now->toIso8601String()]);

        $expiredCount = 0;
        $pendingExpired = Booking::with('property')
            ->expiredPending($now)
            ->orderBy('id')
            ->get();

        foreach ($pendingExpired as $booking) {
            $this->statusService->transition(
                $booking,
                Booking::STATUS_EXPIRED,
                null,
                'Pending payment hold expired automatically.',
                [],
                $today
            );
            $expiredCount++;
            $this->logger->info('Expired pending booking', [
                'booking_id' => $booking->id,
                'reference' => $booking->reference,
            ]);

            $this->sendExpiredNotification($booking);
        }

        $completedCount = 0;
        $toComplete = Booking::where('status', Booking::STATUS_CONFIRMED)
            ->whereDate('check_out', '<', $todayStr)
            ->orderBy('id')
            ->get();

        foreach ($toComplete as $booking) {
            $this->statusService->transition(
                $booking,
                Booking::STATUS_COMPLETED,
                null,
                'Booking marked completed after check-out date.',
                [],
                $today
            );
            $completedCount++;
            $this->logger->info('Completed booking after check-out', [
                'booking_id' => $booking->id,
                'reference' => $booking->reference,
            ]);
        }

        [$idDeleted, $paymentDeleted] = $this->applyRetention($now, $today);

        $rateLimitsPruned = $this->rateLimiter->prune(86400, $now->timestamp);
        $otpsPruned = BookingOtp::where('expires_at', '<', $now->copy()->subDays(7))->delete();

        $summary = [
            'expired_count' => $expiredCount,
            'completed_count' => $completedCount,
            'id_proofs_deleted' => $idDeleted,
            'payment_proofs_deleted' => $paymentDeleted,
            'rate_limits_pruned' => $rateLimitsPruned,
            'otps_pruned' => (int) $otpsPruned,
        ];

        $this->logger->info('Booking maintenance run finished', $summary);

        return $summary;
    }

    /**
     * Apply the three retention rules across completed, cancelled, and expired bookings.
     * Each file is checked individually against its anchor + setting; DB rows are preserved.
     *
     * @return array{0: int, 1: int}
     */
    private function applyRetention(Carbon $now, Carbon $today): array
    {
        $completedIdDays = max(
            1,
            ModuleSetting::getInt(ModuleSetting::KEY_ID_PROOF_RETENTION_DAYS, 30)
        );
        $cancelledExpiredIdDays = max(
            1,
            ModuleSetting::getInt(ModuleSetting::KEY_CANCELLED_EXPIRED_ID_RETENTION_DAYS, 15)
        );
        $paymentDays = max(
            1,
            ModuleSetting::getInt(ModuleSetting::KEY_PAYMENT_PROOF_RETENTION_DAYS, 90)
        );

        $candidates = Booking::with('events')
            ->whereIn('status', [
                Booking::STATUS_COMPLETED,
                Booking::STATUS_CANCELLED,
                Booking::STATUS_EXPIRED,
            ])
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->whereNotNull('id_proof_path')->whereNull('id_proof_deleted_at');
                })->orWhere(function ($q) {
                    $q->whereNotNull('payment_proof_path')->whereNull('payment_proof_deleted_at');
                });
            })
            ->orderBy('id')
            ->get();

        $idDeleted = 0;
        $paymentDeleted = 0;

        foreach ($candidates as $booking) {
            [$anchor, $referenceTime, $idRetentionDays] = $this->resolveRetentionParameters(
                $booking,
                $now,
                $today,
                $completedIdDays,
                $cancelledExpiredIdDays
            );

            if ($anchor === null) {
                continue;
            }

            $dirty = false;

            if (
                !empty($booking->id_proof_path)
                && $booking->id_proof_deleted_at === null
                && $anchor->copy()->addDays($idRetentionDays)->lte($referenceTime)
            ) {
                $this->storage->delete((string) $booking->id_proof_path);
                $booking->id_proof_deleted_at = $now;
                $idDeleted++;
                $dirty = true;
            }

            if (
                !empty($booking->payment_proof_path)
                && $booking->payment_proof_deleted_at === null
                && $anchor->copy()->addDays($paymentDays)->lte($referenceTime)
            ) {
                $this->storage->delete((string) $booking->payment_proof_path);
                $booking->payment_proof_deleted_at = $now;
                $paymentDeleted++;
                $dirty = true;
            }

            if ($dirty) {
                // Preserve updated_at so fallback anchors are not shifted across separate file deletions.
                $booking->timestamps = false;
                $booking->save();
                $booking->timestamps = true;

                $this->logger->info('Deleted retention-expired booking files', [
                    'booking_id' => $booking->id,
                    'reference' => $booking->reference,
                ]);
            }
        }

        return [$idDeleted, $paymentDeleted];
    }

    /**
     * @return array{0: ?Carbon, 1: Carbon, 2: int}
     */
    private function resolveRetentionParameters(
        Booking $booking,
        Carbon $now,
        Carbon $today,
        int $completedIdDays,
        int $cancelledExpiredIdDays
    ): array {
        if ($booking->status === Booking::STATUS_COMPLETED) {
            $anchor = $booking->check_out?->copy()->startOfDay();

            return [$anchor, $today, $completedIdDays];
        }

        $transitionEvent = $booking->events
            ->where('to_status', $booking->status)
            ->last();

        $anchor = $transitionEvent?->created_at ?? $booking->updated_at;

        return [$anchor, $now, $cancelledExpiredIdDays];
    }

    public function execute(): bool
    {
        try {
            $summary = $this->run();
            echo sprintf(
                "Booking maintenance completed: %d expired, %d completed, "
                . "%d ID proofs deleted, %d payment proofs deleted.\n",
                $summary['expired_count'],
                $summary['completed_count'],
                $summary['id_proofs_deleted'],
                $summary['payment_proofs_deleted']
            );

            return true;
        } catch (Throwable $e) {
            $this->logger->error('Booking maintenance run failed', [
                'exception' => get_class($e),
            ]);
            fwrite(STDERR, "Error: {$e->getMessage()}\n");

            return false;
        }
    }

    private function sendExpiredNotification(Booking $booking): void
    {
        try {
            $this->mailer->sendTemplate(
                $booking->email,
                "Booking Hold Expired ({$booking->reference})",
                'emails/bookings/expired.html.twig',
                [
                    'booking' => [
                        'reference' => $booking->reference,
                        'guest_name' => $booking->guest_name,
                        'check_in' => $booking->check_in?->format('Y-m-d'),
                        'check_out' => $booking->check_out?->format('Y-m-d'),
                    ],
                    'property' => [
                        'title' => $booking->property?->title ?? 'Property',
                    ],
                ]
            );
        } catch (RuntimeException $e) {
            $this->logger->warning('Expired booking email skipped or failed', [
                'booking_id' => $booking->id,
                'exception' => get_class($e),
            ]);
        }
    }

    private function initializeDatabase(): ConnectionInterface
    {
        $appPath = __DIR__ . '/../../';
        if (file_exists($appPath . '.env')) {
            Dotenv::createImmutable($appPath)->safeLoad();
        }

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => $_ENV['DB_CONNECTION'] ?? 'mysql',
            'host' => $_ENV['DB_HOST'] ?? 'localhost',
            'port' => $_ENV['DB_PORT'] ?? '3306',
            'database' => $_ENV['DB_DATABASE'] ?? 'dotk_admin',
            'username' => $_ENV['DB_USERNAME'] ?? 'root',
            'password' => $_ENV['DB_PASSWORD'] ?? '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        return $capsule->getConnection();
    }
}

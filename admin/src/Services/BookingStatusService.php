<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingEvent;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * Single authoritative service for booking creation and status transitions.
 * Every accepted transition writes one booking_events audit row.
 */
class BookingStatusService
{
    public const TRANSITIONS = [
        Booking::STATUS_PENDING_PAYMENT => [
            Booking::STATUS_PROCESSING,
            Booking::STATUS_EXPIRED,
            Booking::STATUS_CANCELLED,
        ],
        Booking::STATUS_PROCESSING => [
            Booking::STATUS_CONFIRMED,
            Booking::STATUS_CANCELLED,
        ],
        Booking::STATUS_CONFIRMED => [
            Booking::STATUS_CANCELLED,
            Booking::STATUS_COMPLETED,
        ],
        Booking::STATUS_COMPLETED => [],
        Booking::STATUS_CANCELLED => [],
        Booking::STATUS_EXPIRED => [],
    ];

    private ConnectionInterface $db;

    public function __construct(?ConnectionInterface $db = null)
    {
        $this->db = $db ?? Capsule::connection();
    }

    public function createPendingBooking(array $attributes, ?string $note = null): Booking
    {
        return $this->db->transaction(function () use ($attributes, $note): Booking {
            $attributes['status'] = Booking::STATUS_PENDING_PAYMENT;
            $booking = Booking::create($attributes);

            BookingEvent::create([
                'booking_id' => $booking->id,
                'from_status' => null,
                'to_status' => Booking::STATUS_PENDING_PAYMENT,
                'actor_user_id' => null,
                'note' => $note ?? 'Booking created; dates held pending payment.',
                'created_at' => Carbon::now(),
            ]);

            return $booking;
        });
    }

    public function transition(
        Booking $booking,
        string $toStatus,
        ?int $actorUserId = null,
        ?string $note = null,
        array $updates = [],
        ?Carbon $today = null
    ): Booking {
        $fromStatus = (string) $booking->status;
        $allowed = self::TRANSITIONS[$fromStatus] ?? [];

        if (!in_array($toStatus, $allowed, true)) {
            throw new DomainException(
                "Invalid booking status transition from '{$fromStatus}' to '{$toStatus}'.",
                422
            );
        }

        if ($toStatus === Booking::STATUS_CANCELLED) {
            $reason = trim((string) ($updates['cancelled_reason'] ?? $note ?? ''));
            if ($reason === '') {
                throw new InvalidArgumentException('Cancellation reason is required.', 400);
            }
            if (!$booking->canBeCancelledByAdmin($today)) {
                throw new DomainException(
                    'Bookings can only be cancelled when check-in is at least 1 day away.',
                    422
                );
            }
            $updates['cancelled_reason'] = $reason;
            $updates['cancelled_by'] = $actorUserId;
            $updates['cancelled_at'] = Carbon::now();
        }

        if ($toStatus === Booking::STATUS_CONFIRMED) {
            $updates['verified_by'] = $actorUserId;
            $updates['verified_at'] = Carbon::now();
        }

        return $this->db->transaction(
            function () use ($booking, $fromStatus, $toStatus, $actorUserId, $note, $updates) {
                foreach ($updates as $column => $value) {
                    $booking->$column = $value;
                }
                $booking->status = $toStatus;
                $booking->save();

                BookingEvent::create([
                'booking_id' => $booking->id,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'actor_user_id' => $actorUserId,
                'note' => $note,
                'created_at' => Carbon::now(),
                ]);

                return $booking;
            }
        );
    }
}

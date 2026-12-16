<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Booking;
use App\Models\ModuleSetting;
use App\Models\Property;
use App\Models\PropertyBlackout;
use Carbon\Carbon;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

/**
 * Checks property eligibility, stay constraints, lead/advance windows,
 * blackouts, active bookings, and post-checkout maintenance buffers.
 */
class AvailabilityService
{
    /**
     * Validate dates and availability for booking creation.
     * Callers must hold a FOR UPDATE row lock on $property inside a transaction.
     *
     * @return array{check_in: Carbon, check_out: Carbon, nights: int}
     */
    public function assertBookable(
        ?Property $property,
        string $checkInRaw,
        string $checkOutRaw,
        int $guestsCount,
        ?Carbon $today = null
    ): array {
        if ($property === null || !$property->isPublished()) {
            throw new DomainException('Property not found.', 404);
        }

        if (!$property->is_available) {
            $reason = trim((string) ($property->unavailable_reason ?? ''));
            $message = $reason !== ''
                ? "This property is currently unavailable: {$reason}"
                : 'This property is currently unavailable for booking.';
            throw new DomainException($message, 409);
        }

        if ($guestsCount < 1 || $guestsCount > (int) $property->capacity) {
            throw new InvalidArgumentException(
                sprintf('Guests count must be between 1 and %d.', (int) $property->capacity),
                400
            );
        }

        $checkIn = $this->parseDate($checkInRaw, 'check_in');
        $checkOut = $this->parseDate($checkOutRaw, 'check_out');

        if ($checkOut->lte($checkIn)) {
            throw new InvalidArgumentException('Check-out date must be after check-in date.', 400);
        }

        $nights = (int) $checkIn->diffInDays($checkOut);
        if ($nights < (int) $property->min_stay_days) {
            throw new InvalidArgumentException(
                sprintf('Minimum stay for this property is %d day(s).', (int) $property->min_stay_days),
                400
            );
        }

        if ($nights > (int) $property->max_stay_days) {
            throw new InvalidArgumentException(
                sprintf('Maximum stay for this property is %d day(s).', (int) $property->max_stay_days),
                400
            );
        }

        $todayDate = ($today ?? Carbon::today())->copy()->startOfDay();
        $minLeadDays = max(0, ModuleSetting::getInt(ModuleSetting::KEY_GUEST_MIN_LEAD_DAYS, 1));
        $earliestCheckIn = $todayDate->copy()->addDays($minLeadDays);

        if ($checkIn->lt($earliestCheckIn)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Bookings must be made at least %d day(s) before check-in (earliest check-in: %s).',
                    $minLeadDays,
                    $earliestCheckIn->format('Y-m-d')
                ),
                400
            );
        }

        $advanceDays = max(1, (int) $property->advance_booking_days);
        $latestCheckIn = $todayDate->copy()->addDays($advanceDays);
        if ($checkIn->gt($latestCheckIn)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Check-in cannot be more than %d day(s) in advance (latest check-in: %s).',
                    $advanceDays,
                    $latestCheckIn->format('Y-m-d')
                ),
                400
            );
        }

        // Blackouts are inclusive calendar dates [start_date, end_date].
        // A booking covers nights [check_in, check_out - 1 day].
        $lastNight = $checkOut->copy()->subDay();
        $hasBlackout = PropertyBlackout::where('property_id', $property->id)
            ->where('start_date', '<=', $lastNight->format('Y-m-d'))
            ->where('end_date', '>=', $checkIn->format('Y-m-d'))
            ->exists();

        if ($hasBlackout) {
            throw new DomainException('Selected dates include a blocked maintenance or blackout period.', 409);
        }

        $maintenanceDays = max(0, (int) $property->maintenance_days);
        $reqEndWithBuffer = $checkOut->copy()->addDays($maintenanceDays);

        $holdingBookings = Booking::live()->where('property_id', $property->id)
            ->holdingDatesAt(Carbon::now())
            ->where('check_in', '<', $reqEndWithBuffer->format('Y-m-d'))
            ->get(['id', 'check_in', 'check_out', 'status']);

        foreach ($holdingBookings as $existing) {
            $existingEndWithBuffer = $existing->check_out->copy()->addDays($maintenanceDays);
            if ($existing->check_in->lt($reqEndWithBuffer) && $existingEndWithBuffer->gt($checkIn)) {
                throw new DomainException(
                    'Selected dates are not available (including required post-checkout maintenance buffer).',
                    409
                );
            }
        }

        // Completed bookings release stay dates, but still enforce post-checkout maintenance buffer.
        if ($maintenanceDays > 0) {
            $completedWithTail = Booking::live()->where('property_id', $property->id)
                ->where('status', Booking::STATUS_COMPLETED)
                ->where('check_out', '<', $checkOut->format('Y-m-d'))
                ->where('check_out', '>', $checkIn->copy()->subDays($maintenanceDays)->format('Y-m-d'))
                ->get(['id', 'check_out']);

            foreach ($completedWithTail as $completed) {
                $tailEnd = $completed->check_out->copy()->addDays($maintenanceDays);
                if ($completed->check_out->lt($checkOut) && $tailEnd->gt($checkIn)) {
                    throw new DomainException(
                        'Selected dates overlap a post-checkout maintenance buffer.',
                        409
                    );
                }
            }
        }

        return [
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'nights' => $nights,
        ];
    }

    /**
     * Return blocked date spans (never guest PII) within [from, to] for the public calendar.
     *
     * @return list<array{start_date: string, end_date: string, type: string, reason: ?string}>
     */
    public function getBlockedRanges(Property $property, Carbon $from, Carbon $to): array
    {
        $ranges = [];
        $maintenanceDays = max(0, (int) $property->maintenance_days);
        $fromStr = $from->format('Y-m-d');
        $toStr = $to->format('Y-m-d');

        $blackouts = PropertyBlackout::where('property_id', $property->id)
            ->where('start_date', '<=', $toStr)
            ->where('end_date', '>=', $fromStr)
            ->orderBy('start_date')
            ->get();

        foreach ($blackouts as $blackout) {
            $ranges[] = [
                'start_date' => $blackout->start_date->format('Y-m-d'),
                'end_date' => $blackout->end_date->copy()->addDay()->format('Y-m-d'),
                'type' => 'blackout',
                'reason' => $blackout->reason,
            ];
        }

        $bookings = Booking::live()->where('property_id', $property->id)
            ->holdingDatesAt(Carbon::now())
            ->where('check_in', '<=', $toStr)
            ->orderBy('check_in')
            ->get(['check_in', 'check_out']);

        foreach ($bookings as $booking) {
            $bufferEnd = $booking->check_out->copy()->addDays($maintenanceDays);
            if ($bufferEnd->lte($from)) {
                continue;
            }

            $ranges[] = [
                'start_date' => $booking->check_in->format('Y-m-d'),
                'end_date' => $booking->check_out->format('Y-m-d'),
                'type' => 'booked',
                'reason' => null,
            ];

            if ($maintenanceDays > 0) {
                $ranges[] = [
                    'start_date' => $booking->check_out->format('Y-m-d'),
                    'end_date' => $bufferEnd->format('Y-m-d'),
                    'type' => 'maintenance',
                    'reason' => null,
                ];
            }
        }

        if ($maintenanceDays > 0) {
            $completed = Booking::live()->where('property_id', $property->id)
                ->where('status', Booking::STATUS_COMPLETED)
                ->where('check_out', '<=', $toStr)
                ->where('check_out', '>', $from->copy()->subDays($maintenanceDays)->format('Y-m-d'))
                ->get(['check_out']);

            foreach ($completed as $item) {
                $bufferEnd = $item->check_out->copy()->addDays($maintenanceDays);
                if ($bufferEnd->gt($from)) {
                    $ranges[] = [
                        'start_date' => $item->check_out->format('Y-m-d'),
                        'end_date' => $bufferEnd->format('Y-m-d'),
                        'type' => 'maintenance',
                        'reason' => null,
                    ];
                }
            }
        }

        return $ranges;
    }

    private function parseDate(string $raw, string $field): Carbon
    {
        $trimmed = trim($raw);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
        if (!$dt || $dt->format('Y-m-d') !== $trimmed) {
            throw new InvalidArgumentException("{$field} must be a valid YYYY-MM-DD date.", 400);
        }

        return Carbon::instance($dt)->startOfDay();
    }
}

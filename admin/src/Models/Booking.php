<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    protected $table = 'bookings';

    protected $fillable = [
        'reference',
        'property_id',
        'check_in',
        'check_out',
        'nights',
        'price_per_day',
        'total_amount',
        'advance_amount',
        'balance_amount',
        'balance_due_at',
        'guest_name',
        'phone',
        'email',
        'purpose',
        'guests_count',
        'status',
        'is_test',
        'payment_method',
        'payment_reference',
        'payment_proof_path',
        'payment_proof_deleted_at',
        'id_proof_path',
        'id_proof_deleted_at',
        'expires_at',
        'cancelled_reason',
        'cancelled_by',
        'cancelled_at',
        'refund_note',
        'verified_by',
        'verified_at',
    ];

    protected $casts = [
        'property_id' => 'integer',
        'check_in' => 'date',
        'is_test' => 'boolean',
        'check_out' => 'date',
        'nights' => 'integer',
        'price_per_day' => 'float',
        'total_amount' => 'float',
        'advance_amount' => 'float',
        'balance_amount' => 'float',
        'balance_due_at' => 'datetime',
        'guests_count' => 'integer',
        'payment_proof_deleted_at' => 'datetime',
        'id_proof_deleted_at' => 'datetime',
        'expires_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'verified_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING_PAYMENT,
        self::STATUS_PROCESSING,
        self::STATUS_CONFIRMED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const HOLDING_STATUSES = [
        self::STATUS_PENDING_PAYMENT,
        self::STATUS_PROCESSING,
        self::STATUS_CONFIRMED,
    ];

    public const PAYMENT_METHOD_OFFLINE = 'offline';

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(BookingEvent::class)->orderBy('created_at');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** Bookings made in Dev Mode. They are invalid and never count for real guests. */
    public function scopeTestOnly(Builder $query): Builder
    {
        return $query->where('is_test', true);
    }

    /** Real bookings only: excludes Dev Mode test bookings. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_test', false);
    }

    public function scopeHoldingDates(Builder $query): Builder
    {
        return $query->whereIn('status', self::HOLDING_STATUSES);
    }

    /**
     * Bookings that block dates at the given moment. A pending_payment hold whose
     * expires_at has passed no longer blocks dates, even before the expiry cron
     * has changed its status.
     */
    public function scopeHoldingDatesAt(Builder $query, Carbon $now): Builder
    {
        return $query->whereIn('status', self::HOLDING_STATUSES)
            ->where(function (Builder $q) use ($now) {
                $q->where('status', '!=', self::STATUS_PENDING_PAYMENT)
                    ->orWhereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            });
    }

    public function scopeByStatus(Builder $query, string $status): Builder
    {
        return $query->where('status', $status);
    }

    public function scopeExpiredPending(Builder $query, ?Carbon $now = null): Builder
    {
        $now = $now ?? Carbon::now();

        return $query->where('status', self::STATUS_PENDING_PAYMENT)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now);
    }

    public function holdsDates(): bool
    {
        return in_array($this->status, self::HOLDING_STATUSES, true);
    }

    public function isExpired(?Carbon $now = null): bool
    {
        if ($this->status === self::STATUS_EXPIRED) {
            return true;
        }

        if ($this->status !== self::STATUS_PENDING_PAYMENT || $this->expires_at === null) {
            return false;
        }

        return $this->expires_at->lte($now ?? Carbon::now());
    }

    public function canBeCancelledByAdmin(?Carbon $today = null): bool
    {
        if (!in_array($this->status, self::HOLDING_STATUSES, true)) {
            return false;
        }

        if ($this->check_in === null) {
            return false;
        }

        $today = ($today ?? Carbon::today())->startOfDay();
        $cutoff = $today->copy()->addDay();

        return $this->check_in->copy()->startOfDay()->gte($cutoff);
    }

    public function getStatusBadgeClass(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING_PAYMENT => 'warning',
            self::STATUS_PROCESSING => 'info',
            self::STATUS_CONFIRMED => 'success',
            self::STATUS_COMPLETED => 'primary',
            self::STATUS_CANCELLED => 'danger',
            self::STATUS_EXPIRED => 'secondary',
            default => 'secondary',
        };
    }

    public function getStatusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING_PAYMENT => 'Pending Payment',
            self::STATUS_PROCESSING => 'Processing',
            self::STATUS_CONFIRMED => 'Confirmed',
            self::STATUS_COMPLETED => 'Completed',
            self::STATUS_CANCELLED => 'Cancelled',
            self::STATUS_EXPIRED => 'Expired',
            default => ucfirst(str_replace('_', ' ', (string) $this->status)),
        };
    }

    /**
     * Generate a cryptographically random, non-guessable booking reference.
     */
    public static function generateReference(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < 10; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return 'BK-' . substr($code, 0, 5) . '-' . substr($code, 5, 5);
    }

    public function toPublicArray(): array
    {
        return [
            'reference' => $this->reference,
            'propertyId' => $this->property_id,
            'propertyTitle' => $this->property?->title,
            'propertySlug' => $this->property?->slug,
            'checkIn' => $this->check_in?->format('Y-m-d'),
            'checkOut' => $this->check_out?->format('Y-m-d'),
            'nights' => (int) $this->nights,
            'pricePerDay' => (float) $this->price_per_day,
            'totalAmount' => (float) $this->total_amount,
            'advanceAmount' => $this->advance_amount !== null ? (float) $this->advance_amount : null,
            'balanceAmount' => $this->balance_amount !== null ? (float) $this->balance_amount : null,
            'balanceDueAt' => $this->balance_due_at?->toIso8601String(),
            'guestName' => $this->guest_name,
            'guestsCount' => (int) $this->guests_count,
            'status' => $this->status,
            'statusLabel' => $this->getStatusLabel(),
            'paymentMethod' => $this->payment_method,
            'paymentReference' => $this->payment_reference,
            'hasPaymentProof' => !empty($this->payment_proof_path) && $this->payment_proof_deleted_at === null,
            'hasIdProof' => !empty($this->id_proof_path) && $this->id_proof_deleted_at === null,
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'cancelledReason' => $this->cancelled_reason,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}

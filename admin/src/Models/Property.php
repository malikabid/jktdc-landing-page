<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Property extends Model
{
    protected $table = 'properties';

    protected $fillable = [
        'title',
        'slug',
        'type',
        'district',
        'address',
        'map_url',
        'description',
        'price_per_day',
        'advance_amount',
        'capacity',
        'amenities',
        'is_available',
        'unavailable_reason',
        'min_stay_days',
        'max_stay_days',
        'advance_booking_days',
        'maintenance_days',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'price_per_day' => 'float',
        'advance_amount' => 'float',
        'capacity' => 'integer',
        'amenities' => 'array',
        'is_available' => 'boolean',
        'min_stay_days' => 'integer',
        'max_stay_days' => 'integer',
        'advance_booking_days' => 'integer',
        'maintenance_days' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public const TYPE_MARRIAGE_HALL = 'marriage_hall';
    public const TYPE_TOURIST_HUT = 'tourist_hut';

    public const TYPES = [
        self::TYPE_MARRIAGE_HALL,
        self::TYPE_TOURIST_HUT,
    ];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
    ];

    public const DISTRICTS = [
        'Anantnag',
        'Bandipora',
        'Baramulla',
        'Budgam',
        'Ganderbal',
        'Kulgam',
        'Kupwara',
        'Pulwama',
        'Shopian',
        'Srinagar',
    ];

    public function images(): HasMany
    {
        return $this->hasMany(PropertyImage::class)->orderBy('sort_order');
    }

    public function blackouts(): HasMany
    {
        return $this->hasMany(PropertyBlackout::class)->orderBy('start_date');
    }

    public function rates(): HasMany
    {
        return $this->hasMany(PropertyRate::class)->orderBy('sort_order')->orderBy('id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_available', true);
    }

    public function scopeByType(Builder $query, string $type): Builder
    {
        return $query->where('type', $type);
    }

    public function scopeByDistrict(Builder $query, string $district): Builder
    {
        return $query->where('district', $district);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function isBookable(): bool
    {
        return $this->isPublished() && (bool) $this->is_available;
    }

    public function getStatusBadgeClass(): string
    {
        return match ($this->status) {
            self::STATUS_PUBLISHED => 'success',
            self::STATUS_DRAFT => 'secondary',
            default => 'secondary',
        };
    }

    public function getTypeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_MARRIAGE_HALL => 'Marriage Hall',
            self::TYPE_TOURIST_HUT => 'Tourist Hut',
            default => ucfirst(str_replace('_', ' ', (string) $this->type)),
        };
    }

    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'type' => $this->type,
            'typeLabel' => $this->getTypeLabel(),
            'district' => $this->district,
            'address' => $this->address,
            'mapUrl' => $this->map_url,
            'description' => $this->description,
            'pricePerDay' => (float) $this->price_per_day,
            'advanceAmount' => $this->advance_amount !== null ? (float) $this->advance_amount : null,
            'rates' => $this->rates->map(fn (PropertyRate $r) => [
                'label' => $r->label,
                'amount' => (float) $r->amount,
            ])->values()->toArray(),
            'capacity' => (int) $this->capacity,
            'amenities' => is_array($this->amenities) ? $this->amenities : [],
            'isAvailable' => (bool) $this->is_available,
            'unavailableReason' => $this->is_available ? null : $this->unavailable_reason,
            'minStayDays' => (int) $this->min_stay_days,
            'maxStayDays' => (int) $this->max_stay_days,
            'advanceBookingDays' => (int) $this->advance_booking_days,
            'maintenanceDays' => (int) $this->maintenance_days,
            'images' => $this->images->map(fn (PropertyImage $img) => [
                'id' => $img->id,
                'url' => $img->getUrl(),
                'sortOrder' => (int) $img->sort_order,
            ])->values()->toArray(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BookingOtp extends Model
{
    protected $table = 'booking_otps';

    public $timestamps = false;

    protected $fillable = [
        'email',
        'code_hash',
        'expires_at',
        'attempts',
        'consumed_at',
        'ip',
        'created_at',
    ];

    protected $hidden = [
        'code_hash',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function scopeUnconsumed(Builder $query): Builder
    {
        return $query->whereNull('consumed_at');
    }

    public function scopeForEmail(Builder $query, string $email): Builder
    {
        return $query->where('email', strtolower(trim($email)));
    }

    public function isExpired(?Carbon $now = null): bool
    {
        return $this->expires_at === null || $this->expires_at->lte($now ?? Carbon::now());
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    public function isLocked(int $maxAttempts): bool
    {
        return $this->attempts >= $maxAttempts;
    }

    public function verifyCode(string $plainCode): bool
    {
        return password_verify($plainCode, (string) $this->code_hash);
    }

    public function toPublicArray(): array
    {
        return [
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'consumed' => $this->isConsumed(),
        ];
    }
}

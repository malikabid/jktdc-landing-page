<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RateLimit extends Model
{
    protected $table = 'rate_limits';

    public $timestamps = false;

    protected $fillable = [
        'key',
        'window_start',
        'hits',
    ];

    protected $casts = [
        'window_start' => 'integer',
        'hits' => 'integer',
    ];

    public function toPublicArray(): array
    {
        return [
            'windowStart' => $this->window_start,
            'hits' => $this->hits,
        ];
    }
}

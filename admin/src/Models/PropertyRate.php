<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyRate extends Model
{
    protected $table = 'property_rates';

    protected $fillable = [
        'property_id',
        'label',
        'amount',
        'sort_order',
    ];

    protected $casts = [
        'property_id' => 'integer',
        'amount' => 'float',
        'sort_order' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}

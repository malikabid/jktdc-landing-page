<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyImage extends Model
{
    protected $table = 'property_images';

    protected $fillable = [
        'property_id',
        'file_path',
        'sort_order',
    ];

    protected $casts = [
        'property_id' => 'integer',
        'sort_order' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function getUrl(): string
    {
        if (str_starts_with($this->file_path, '/pub/')) {
            return $this->file_path;
        }

        return '/pub/properties/' . ltrim($this->file_path, '/');
    }
}

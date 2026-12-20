<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyPaymentAccount extends Model
{
    protected $table = 'property_payment_accounts';

    protected $fillable = [
        'property_id',
        'use_global',
        'account_name',
        'account_number_enc',
        'bank_branch',
        'ifsc',
        'upi_id',
        'upi_number',
        'upi_qr_path',
    ];

    protected $casts = [
        'property_id' => 'integer',
        'use_global' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}

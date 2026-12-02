<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SettingsAudit extends Model
{
    protected $table = 'settings_audit';

    public $timestamps = false;

    protected $fillable = [
        'key',
        'actor_user_id',
        'changed_at',
        'action',
    ];

    protected $casts = [
        'actor_user_id' => 'integer',
        'changed_at' => 'datetime',
    ];

    public const ACTION_SET = 'set';
    public const ACTION_CLEARED = 'cleared';

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}

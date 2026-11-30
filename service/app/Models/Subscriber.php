<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Subscriber extends Model
{
    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_INACTIVE = 'INACTIVE';
    public const STATUS_SUSPENDED = 'SUSPENDED';

    protected $fillable = [
        'subscriber_id',
        'status',
        'grace_attempts',
        'opted_in_at',
        'opted_out_at',
        'suspended_at',
    ];

    protected $casts = [
        'opted_in_at' => 'datetime',
        'opted_out_at' => 'datetime',
        'suspended_at' => 'datetime',
    ];

    public function chargeAttempts(): HasMany
    {
        return $this->hasMany(ChargeAttempt::class);
    }
}

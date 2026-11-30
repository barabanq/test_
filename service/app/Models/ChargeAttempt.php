<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChargeAttempt extends Model
{
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_SUCCESS = 'SUCCESS';
    public const STATUS_RETRYABLE_FAILED = 'RETRYABLE_FAILED';
    public const STATUS_PERMANENT_FAILED = 'PERMANENT_FAILED';
    public const STATUS_DUPLICATE = 'DUPLICATE';

    protected $fillable = [
        'subscriber_id',
        'billing_date',
        'external_trx_id',
        'amount',
        'currency',
        'status',
        'platform_status_code',
        'reference_id',
        'internal_trx_id',
        'attempt_count',
    ];

    protected $casts = [
        'billing_date' => 'date:Y-m-d',
    ];

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class);
    }
}

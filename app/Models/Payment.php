<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'order_id', 'plugin_id', 'method', 'tender_label', 'amount', 'tendered', 'change_given', 'currency', 'status', 'merchant_ref',
        'reference', 'receipt', 'idempotency_key', 'payer', 'staff_id', 'message', 'meta', 'last_polled_at', 'completed_at', 'shift_id',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array', 'last_polled_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isFinal(): bool
    {
        return $this->status !== self::PENDING;
    }

    /** Cents already settled on an order. */
    public static function paidCents(int $orderId): int
    {
        return (int) round(((float) self::where('order_id', $orderId)->where('status', self::SUCCEEDED)->sum('amount')) * 100);
    }

    public static function hasPending(int $orderId): bool
    {
        return self::where('order_id', $orderId)->where('status', self::PENDING)->exists();
    }
}

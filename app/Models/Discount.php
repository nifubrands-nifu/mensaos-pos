<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One adjustment on an order or on one line. A surcharge is the same row with sign +1.
 * type: percent | fixed_amount | coupon | flyer | price_category | rounding.
 * kind: manual | discretionary | coupon | flyer | card | name | category | service | rounding (what the screen calls it).
 */
class Discount extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id', 'order_item_id', 'type', 'source', 'value', 'stackable', 'applied_by_staff_id',
        'sign', 'label', 'kind', 'customer_id', 'price_category_id', 'coupon_id', 'preset_id', 'system', 'detail',
    ];

    protected function casts(): array
    {
        return ['value' => 'float', 'stackable' => 'boolean', 'system' => 'boolean', 'sign' => 'integer', 'detail' => 'array'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** How the amount is worked out: percent | cash | flyer | price_category | rounding. */
    public function math(): string
    {
        return match ($this->type) {
            'percent' => 'percent',
            'fixed_amount' => 'cash',
            'coupon' => ($this->detail['mode'] ?? 'percent') === 'fixed_amount' ? 'cash' : 'percent',
            default => $this->type,
        };
    }

    public function isSurcharge(): bool
    {
        return (int) ($this->sign ?? -1) > 0;
    }
}

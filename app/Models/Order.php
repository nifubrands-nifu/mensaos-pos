<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    public const CREATED_AT = 'opened_at';

    public const UPDATED_AT = null;

    /** Statuses in which the ticket still exists on the floor (the table stays taken). */
    public const LIVE = ['open', 'held', 'printed', 'guest_bill_printed'];

    /** Statuses in which items may still be added or changed. */
    public const EDITABLE = ['open', 'printed'];

    protected $fillable = [
        'external_number',
        'order_type', 'table_id', 'active_table_id', 'tab_name', 'customer_phone', 'waiter_id',
        'guest_count', 'status', 'discount_pct', 'surcharge_pct', 'opened_at', 'closed_at',
        'revision', 'top_priority', 'held_at', 'close_reason', 'closed_by_staff_id', 'fired_course', 'fired_courses',
        'merged_into_order_id', 'split_from_order_id', 'offschedule_price_list_id', 'service_declined',
        'fulfilment', 'delivery_address', 'delivery_status', 'courier_staff_id', 'dispatched_at', 'delivered_at', 'promised_at', 'collected_at',
        'carried_from_shift_id', 'carried_at', 'order_type_code',
        'delivery_state', 'delivery_version', 'delivery_customer_id', 'delivery_address_id', 'delivery_zone_code', 'delivery_zone_override', 'delivery_fee_cents', 'delivery_fee_json', 'delivery_policy',
        'delivery_notes', 'delivery_comment', 'prep_at', 'prep_started_at', 'packed_at', 'packed_by_staff_id', 'pack_bags', 'pack_note', 'return_due_at', 'returned_at', 'return_cash_cents', 'return_note',
        'pod_type', 'pod_note', 'delivery_closed_at', 'delivery_closed_by_staff_id', 'problem_comment', 'problem_at', 'problem_by_staff_id', 'cancel_reason_code', 'cancel_comment', 'writeoff_reason_code',
        'high_risk_ack_by_staff_id', 'high_risk_ack_at',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'held_at' => 'datetime',
            'discount_pct' => 'float',
            'surcharge_pct' => 'float',
            'revision' => 'integer',
            'top_priority' => 'boolean',
            'promised_at' => 'datetime', 'dispatched_at' => 'datetime', 'delivered_at' => 'datetime', 'collected_at' => 'datetime', 'carried_at' => 'datetime', 'prep_at' => 'datetime', 'prep_started_at' => 'datetime', 'packed_at' => 'datetime', 'return_due_at' => 'datetime', 'returned_at' => 'datetime', 'delivery_closed_at' => 'datetime', 'problem_at' => 'datetime',
            'fired_courses' => 'array', 'delivery_fee_json' => 'array', 'delivery_policy' => 'array', 'delivery_zone_override' => 'boolean',
        ];
    }

    /** The last course released to the kitchen for a guest: a per-guest value when that guest was fired on their own, else the order's. */
    public function firedFor(?int $guest): int
    {
        $map = (array) ($this->fired_courses ?? []);

        return max((int) $this->fired_course, (int) ($map[(string) $guest] ?? 0));
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'closed_by_staff_id');
    }

    public function waiter(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'waiter_id');
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(RestaurantTable::class, 'table_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('guest_number')->orderBy('id');
    }

    public function guests(): HasMany
    {
        return $this->hasMany(OrderGuest::class)->orderBy('sequence_no');
    }

    /** Sum of the order-level percentage rows (sign -1 = discounts, +1 = surcharges), for the legacy summary fields. */
    public function adjustmentPct(int $sign): float
    {
        $rows = $this->relationLoaded('discounts') ? $this->discounts : $this->discounts()->get();

        return (float) $rows->filter(fn (Discount $d) => $d->order_item_id === null && $d->math() === 'percent' && ($d->isSurcharge() ? 1 : -1) === $sign)
            ->sum('value');
    }

    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class);
    }
}

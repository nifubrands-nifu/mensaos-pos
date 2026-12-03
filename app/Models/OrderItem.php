<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One ticket line, or one modifier row hanging off a line (parent_id).
 * name and unit_price are snapshots taken when the line was added, so
 * later catalog edits never change an existing order.
 */
class OrderItem extends Model
{
    use SoftDeletes;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    /** Not yet sent to the kitchen: freely editable. */
    public const NEW = 'new';

    protected $fillable = [
        'order_id', 'item_id', 'parent_id', 'price_list_id', 'name', 'size_name', 'course', 'guest_number',
        'qty', 'unit_price', 'is_modifier', 'is_comment', 'status', 'client_key', 'sent_at',
        'created_by_staff_id', 'course_no', 'half', 'default_qty', 'option_id', 'ingredient_id', 'split_item_id',
        'is_split', 'mix_group_id', 'mix_ratio', 'gross_qty', 'entry_source',
        'original_unit_price', 'original_price_list_id', 'price_list_override_id',
        'ticket_id', 'cooking_at', 'served_at', 'chef_id', 'assigned_at', 'ready_at',
    ];

    protected function casts(): array
    {
        return [
            'qty' => 'float',
            'unit_price' => 'float',
            'is_modifier' => 'boolean',
            'is_comment' => 'boolean',
            'is_split' => 'boolean',
            'mix_ratio' => 'float',
            'gross_qty' => 'float',
            'sent_at' => 'datetime',
            'cooking_at' => 'datetime',
            'served_at' => 'datetime',
            'assigned_at' => 'datetime',
            'ready_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    public function isSent(): bool
    {
        return $this->status !== self::NEW;
    }
}

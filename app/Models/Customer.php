<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $fillable = [
        'name', 'phone', 'card_number', 'discount_percent', 'price_category_id', 'stackable', 'allow_manual_entry', 'is_active',
        'company_id', 'email', 'notes', 'delivery_high_risk', 'delivery_risk_note', 'phone_normalised',
        'data_consent', 'data_consent_at', 'notify_order_status',
    ];

    protected function casts(): array
    {
        return [
            'discount_percent' => 'float', 'stackable' => 'boolean', 'allow_manual_entry' => 'boolean', 'is_active' => 'boolean', 'delivery_high_risk' => 'boolean',
        ];
    }
}

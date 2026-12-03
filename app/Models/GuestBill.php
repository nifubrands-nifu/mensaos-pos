<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GuestBill extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'order_id', 'guest_numbers', 'subtotal', 'discount', 'surcharge', 'tax', 'total', 'status',
        'printed_by_staff_id', 'printed_at', 'voided_by_staff_id', 'void_authorized_by_staff_id', 'voided_at', 'void_reason', 'tax_lines',
    ];

    protected function casts(): array
    {
        return ['guest_numbers' => 'array', 'tax_lines' => 'array', 'printed_at' => 'datetime', 'voided_at' => 'datetime'];
    }
}

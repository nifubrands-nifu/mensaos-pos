<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    /** True while the Back Office's own changes are being applied here, so they are not echoed straight back. */
    public static bool $applyingRemote = false;

    protected $fillable = ['kind', 'status', 'starts_at', 'duration_minutes', 'table_ids', 'guests', 'customer_name', 'phone', 'customer_id', 'comments', 'prepaid', 'company_id', 'order_id', 'created_by_staff_id', 'cancel_reason', 'external_number', 'source', 'arrived_at', 'deposit_status', 'deposit_asked', 'deposit_due_at', 'started_at', 'remind'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'table_ids' => 'array', 'arrived_at' => 'datetime', 'deposit_due_at' => 'datetime', 'started_at' => 'datetime', 'remind' => 'boolean'];
    }
}

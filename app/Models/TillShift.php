<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TillShift extends Model
{
    protected $fillable = ['cashier_id', 'status', 'opening_float', 'opened_at', 'closed_at', 'expected_cash', 'counted_cash', 'variance', 'closed_by_id', 'handed_to_id', 'note', 'open_note', 'opened_by_id', 'count_result', 'count_attempts', 'variance_entry_id', 'cashier_staff_id'];

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceSession extends Model
{
    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = [
        'uuid', 'staff_id', 'clock_in_at', 'clock_out_at', 'clock_in_source',
        'clock_out_source', 'active_staff_id', 'accepted_in_at', 'accepted_out_at', 'accept_rule', 'accepted_minutes', 'accepted_by_staff_id', 'accepted_at', 'is_manual', 'note', 'voided_at',
    ];

    /** A deleted attendance stays on record (voided) but no list, report or total counts it. */
    protected static function booted(): void
    {
        // Until the attendance-control migration has run there is no voided_at column; the scope then does nothing instead of breaking every query.
        static::addGlobalScope('not_voided', function ($q) {
            static $has = null;
            $has ??= \Illuminate\Support\Facades\Schema::hasColumn('attendance_sessions', 'voided_at');
            if ($has) {
                $q->whereNull($q->getModel()->getTable().'.voided_at');
            }
        });
    }

    protected function casts(): array
    {
        return ['clock_in_at' => 'datetime', 'clock_out_at' => 'datetime', 'accepted_in_at' => 'datetime', 'accepted_out_at' => 'datetime', 'accepted_at' => 'datetime', 'voided_at' => 'datetime', 'is_manual' => 'boolean'];
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AttendanceEvent::class, 'session_id');
    }

    public function isActive(): bool
    {
        return $this->clock_out_at === null;
    }
}

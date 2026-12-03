<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Immutable source event. Corrections never edit these rows; they are
 * recorded as attendance_adjustments against the session.
 */
class AttendanceEvent extends Model
{
    public const CLOCK_IN = 'CLOCK_IN';

    public const CLOCK_OUT = 'CLOCK_OUT';

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = null;

    protected $fillable = ['uuid', 'staff_id', 'session_id', 'event', 'occurred_at', 'source', 'meta'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'meta' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Attendance events are immutable.'));
        static::deleting(fn () => throw new LogicException('Attendance events are immutable.'));
    }
}

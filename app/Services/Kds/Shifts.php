<?php

namespace App\Services\Kds;

use App\Exceptions\ApiException;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;

/**
 * The kitchen shift. Orders can reach the kitchen before it opens and they show on the screen, but nothing can be taken, made ready or
 * produced until a person starts the shift with their own code. The wait of a ticket is counted from the moment the shift started.
 */
class Shifts
{
    public function __construct(private readonly KdsCodes $codes) {}

    public function current(): ?object
    {
        return DB::table('kds_shifts')->whereNull('ended_at')->orderByDesc('id')->first();
    }

    /** @return array<string, mixed> what the screen shows */
    public function summary(): array
    {
        $s = $this->current();
        if (! $s) {
            $last = DB::table('kds_shifts')->orderByDesc('id')->first();

            return ['open' => false, 'last_ended_at' => $last?->ended_at ? \Illuminate\Support\Carbon::parse($last->ended_at)->toIso8601String() : null];
        }

        return ['open' => true, 'id' => (int) $s->id, 'started_at' => \Illuminate\Support\Carbon::parse($s->started_at)->toIso8601String(), 'started_by' => DB::table('staff')->where('id', $s->started_by)->value('name')];
    }

    public function requireOpen(): object
    {
        return $this->current() ?? throw new ApiException('The kitchen shift has not started. Start the shift with your code first.', 'SHIFT_NOT_STARTED', 409);
    }

    public function start(Staff $by, ?string $screen = null): object
    {
        if ($open = $this->current()) {
            return $open;                                                       // already running: starting twice changes nothing
        }
        $id = DB::table('kds_shifts')->insertGetId(['started_by' => $by->id, 'started_at' => now(), 'screen' => $screen, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('kds_events')->insert(['type' => 'shift.started', 'staff_id' => $by->id, 'payload' => json_encode(['shift_id' => $id]), 'created_at' => now()]);

        return DB::table('kds_shifts')->find($id);
    }

    /** The person who started it, a head chef, or someone with the manage right closes it. */
    public function end(Staff $by, bool $manage): object
    {
        $s = $this->current() ?? throw new ApiException('There is no kitchen shift to end.', 'NO_SHIFT', 409);
        if ((int) $s->started_by !== $by->id && ! $manage && $this->codes->role($by->id) !== 'head') {
            throw new ApiException('Only the person who started the shift, the head chef or a manager can end it.', 'NOT_ALLOWED', 403);
        }
        DB::table('kds_shifts')->where('id', $s->id)->update(['ended_at' => now(), 'ended_by' => $by->id, 'updated_at' => now()]);
        DB::table('kds_events')->insert(['type' => 'shift.ended', 'staff_id' => $by->id, 'payload' => json_encode(['shift_id' => $s->id]), 'created_at' => now()]);

        return DB::table('kds_shifts')->find($s->id);
    }
}

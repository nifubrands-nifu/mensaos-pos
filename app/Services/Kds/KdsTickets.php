<?php

namespace App\Services\Kds;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Kitchen\KitchenService;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * The two-stage bump (guide section 4): new -> preparing (a chef's code) -> ready (classified against the strict and the load-adjusted standard).
 * Everything stamped here is written once and never edited; a recall puts the lines back in the queue but keeps the first classification.
 */
class KdsTickets
{
    public function __construct(private readonly Standards $standards, private readonly Load $load, private readonly KitchenService $kitchen) {}

    /** Freezes the standard and the load at the moment the ticket is first seen. Safe to call again. */
    public function freeze(PrintJob $job): void
    {
        if ($job->sopt_sec !== null || $job->kind !== 'kitchen') {
            return;
        }
        $s = $this->standards->sopt($job->id)['sopt_sec'];
        $l = $this->load->current();
        PrintJob::where('id', $job->id)->whereNull('sopt_sec')->update(['sopt_sec' => $s, 'target_sec' => (int) round($s * $l['multiplier']), 'load_level' => $l['level']]);
        $job->refresh();
    }

    /** Bump 1: the chef takes the ticket. Stores who and when, and the wait (preparing_at - fired_at). */
    public function prepare(Staff $staff, int $jobId): array
    {
        $out = DB::transaction(function () use ($staff, $jobId) {
            $job = PrintJob::lockForUpdate()->where('kind', 'kitchen')->find($jobId) ?? throw new ApiException('Ticket not found.', 'NOT_FOUND', 404);
            $order = Order::find($job->order_id);
            if (! $order || ! $order->isLive()) {
                throw new ApiException('That order is closed.', 'ORDER_NOT_EDITABLE', 409);
            }
            if ($job->bumped_at) {
                throw new ApiException('That ticket is already ready.', 'BAD_STATE', 409);
            }
            $this->freeze($job);
            if ($job->preparing_at) {
                return ['ticket_id' => $job->id, 'repeat' => true, 'preparing_by' => $job->preparing_by, 'wait_sec' => (int) $job->wait_sec];
            }
            $from = $job->created_at;                                   // a ticket that waited for the shift to open is counted from the shift start
            if (($sh = DB::table('kds_shifts')->whereNull('ended_at')->orderByDesc('id')->first()) && \Illuminate\Support\Carbon::parse($sh->started_at)->gt($from)) {
                $from = \Illuminate\Support\Carbon::parse($sh->started_at);
            }
            $wait = max(0, (int) $from->diffInSeconds(now()));
            $job->forceFill(['preparing_by' => $staff->id, 'preparing_at' => now(), 'wait_sec' => $wait])->save();
            OrderItem::where('ticket_id', $job->id)->where('is_modifier', false)->where('status', 'queued')
                ->update(['status' => 'cooking', 'cooking_at' => now(), 'chef_id' => $staff->id, 'assigned_at' => now()]);
            Order::where('id', $job->order_id)->increment('revision');
            DB::table('kds_events')->insert(['type' => 'ticket.preparing', 'ticket_id' => $job->id, 'staff_id' => $staff->id, 'payload' => json_encode(['wait_sec' => $wait]), 'created_at' => now()]);
            AuditLogger::log(AuditEvents::KITCHEN_ITEM_STATUS, $job->order_id, ['ticket_id' => $job->id, 'to' => 'preparing', 'wait_sec' => $wait], null, $staff->id, ['entity_type' => 'print_job', 'entity_id' => $job->id]);

            return ['ticket_id' => $job->id, 'repeat' => false, 'preparing_by' => $staff->id, 'wait_sec' => $wait];
        });

        return $out;
    }

    /** Bump 2: ready. Classifies the prep time; late or worse needs a reason code. */
    public function ready(Staff $staff, int $jobId, ?string $reason): array
    {
        $cfg = KdsSettings::get();
        $res = DB::transaction(function () use ($staff, $jobId, $reason, $cfg) {
            $job = PrintJob::lockForUpdate()->where('kind', 'kitchen')->find($jobId) ?? throw new ApiException('Ticket not found.', 'NOT_FOUND', 404);
            $this->freeze($job);
            if ($job->class_strict) {
                // already classified once (a recall came back to ready): the first classification stands
                $this->kitchen->bump($staff, $job->id, $staff->id);

                return ['ticket_id' => $job->id, 'class_strict' => $job->class_strict, 'class_adjusted' => $job->class_adjusted, 'prep_sec' => (int) $job->prep_sec, 'repeat' => true];
            }
            $bulk = ! $job->preparing_at || OrderItem::where('ticket_id', $job->id)->where('is_modifier', false)->where('is_comment', false)->whereNull('cooking_at')->exists();
            $from = $job->preparing_at ?? $job->created_at;
            $prep = max(0, (int) $from->diffInSeconds(now()));
            $sopt = max(1, (int) $job->sopt_sec);
            $target = max(1, (int) ($job->target_sec ?: $sopt));
            $strict = KdsSettings::classify($prep / $sopt * 100, $cfg['bands']);
            $adj = KdsSettings::classify($prep / $target * 100, $cfg['bands']);
            $from_ = $cfg['reason_required_from'];
            if ($from_ !== 'never' && KdsSettings::ORDER[$strict] >= KdsSettings::ORDER[$from_]) {
                if (! $reason || ! isset($cfg['reasons'][$reason])) {
                    throw new ApiException('This ticket ran late. Choose a reason.', 'REASON_REQUIRED', 422, ['reasons' => $cfg['reasons'], 'class' => $strict]);
                }
            } else {
                $reason = null;
            }
            $this->kitchen->bump($staff, $job->id, $job->preparing_by ?: $staff->id);
            $job->forceFill(['ready_at' => now(), 'ready_by' => $staff->id, 'prep_sec' => $prep, 'wait_sec' => $job->wait_sec ?? max(0, (int) $job->created_at->diffInSeconds($from)),
                'class_strict' => $strict, 'class_adjusted' => $adj, 'reason_code' => $reason, 'bulk_bump' => $bulk])->save();
            DB::table('kds_events')->insert(['type' => 'ticket.ready', 'ticket_id' => $job->id, 'staff_id' => $staff->id, 'created_at' => now(),
                'payload' => json_encode(['prep_sec' => $prep, 'wait_sec' => (int) ($job->wait_sec ?? 0), 'sopt_sec' => $sopt, 'load_level' => $job->load_level, 'class_strict' => $strict, 'class_adjusted' => $adj, 'reason' => $reason, 'bulk' => $bulk, 'review' => $strict === 'early'])]);

            return ['ticket_id' => $job->id, 'class_strict' => $strict, 'class_adjusted' => $adj, 'prep_sec' => $prep, 'bulk_bump' => $bulk, 'flagged_early' => $strict === 'early', 'repeat' => false];
        });

        return $res;
    }

    /** What the live board adds to each ticket: the clocks and the stage. */
    public function overlay(PrintJob $job): array
    {
        $this->freeze($job);
        $chef = $job->preparing_by ? Staff::find($job->preparing_by)?->name : null;
        $stage = $job->bumped_at ? 'ready' : ($job->preparing_at ? 'preparing' : 'new');

        return ['stage' => $stage, 'sopt_sec' => (int) $job->sopt_sec, 'target_sec' => (int) $job->target_sec, 'load_level' => $job->load_level, 'preparing_by' => $chef,
            'preparing_at' => $job->preparing_at?->toIso8601String(), 'wait_sec' => $job->wait_sec, 'class_adjusted' => $job->class_adjusted];
    }
}

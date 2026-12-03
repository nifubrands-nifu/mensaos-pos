<?php

namespace App\Services\Kds\Board;

use App\Exceptions\ApiException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Detailed kitchen reports for a date range, each as columns + rows + tiles so one screen (and one CSV button) serves all of them:
 * shift, production, wastage, batch, write-offs, order prep times, order prep by chef, kitchen efficiency.
 * Sources: kds_shifts, kds_batches and their movements, shelf_events (storage control), and the classified ticket.ready events.
 */
class KitchenReports
{
    public const REPORTS = ['shift' => 'Shift report', 'production' => 'Production report', 'wastage' => 'Wastage report', 'batch' => 'Batch report', 'writeoffs' => 'Write-offs',
        'prep_times' => 'Order prep times', 'prep_by_chef' => 'Order prep by chef', 'efficiency' => 'Kitchen efficiency'];

    /** @return array{title: string, from: string, to: string, tiles: list<array{label: string, value: string}>, columns: list<array{k: string, label: string}>, rows: list<array<string, mixed>>} */
    public function run(string $report, ?string $from, ?string $to): array
    {
        isset(self::REPORTS[$report]) || throw new ApiException('Unknown kitchen report.', 'BAD_VALUE', 422);
        $a = Carbon::parse($from ?: now()->subDays(6)->toDateString())->startOfDay();
        $b = Carbon::parse($to ?: now()->toDateString())->endOfDay();
        if ($b->lt($a) || $a->diffInDays($b) > 92) {
            throw new ApiException('Choose a range of at most 92 days, from earlier to later.', 'BAD_VALUE', 422);
        }
        $r = $this->{'r_'.$report}($a, $b);

        return ['title' => self::REPORTS[$report], 'from' => $a->toDateString(), 'to' => $b->toDateString()] + $r;
    }

    private function names(): \Illuminate\Support\Collection
    {
        return DB::table('staff')->pluck('name', 'id');
    }

    private static function dur(?float $sec): string
    {
        if ($sec === null) {
            return '';
        }
        $s = (int) round($sec);

        return intdiv($s, 60).'m '.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT).'s';
    }

    /** @return list<array<string, mixed>> ticket.ready payloads with at and staff_id */
    private function tickets(Carbon $a, Carbon $b): array
    {
        $out = [];
        DB::table('kds_events')->where('type', 'ticket.ready')->whereBetween('created_at', [$a, $b])->orderBy('id')->chunk(500, function ($rows) use (&$out) {
            foreach ($rows as $r) {
                $out[] = (json_decode((string) $r->payload, true) ?: []) + ['at' => $r->created_at, 'staff_id' => $r->staff_id];
            }
        });

        return $out;
    }

    private static function on(array $x): bool
    {
        return in_array($x['class_strict'] ?? '', ['early', 'on_time'], true);
    }

    private function r_shift(Carbon $a, Carbon $b): array
    {
        $names = $this->names();
        $rows = [];
        foreach (DB::table('kds_shifts')->whereBetween('started_at', [$a, $b])->orderBy('started_at')->get() as $s) {
            $end = $s->ended_at ? Carbon::parse($s->ended_at) : null;
            $till = $end ?? now();
            $tickets = DB::table('kds_events')->where('type', 'ticket.ready')->whereBetween('created_at', [$s->started_at, $till])->count();
            $made = Schema::hasTable('kds_batches') ? DB::table('kds_batches')->whereBetween('produced_at', [$s->started_at, $till])->count() : 0;
            $waste = DB::table('kds_batch_movements')->where('type', 'wasted')->whereBetween('created_at', [$s->started_at, $till])->sum('qty');
            $rows[] = ['started' => $s->started_at, 'ended' => $s->ended_at ?: 'Open', 'hours' => round(Carbon::parse($s->started_at)->diffInMinutes($till) / 60, 2), 'started_by' => $names[$s->started_by] ?? '', 'ended_by' => $names[$s->ended_by] ?? '',
                'screen' => $s->screen, 'tickets' => $tickets, 'batches' => $made, 'wasted_qty' => round((float) $waste, 3)];
        }

        return ['tiles' => [['label' => 'Shifts', 'value' => (string) count($rows)], ['label' => 'Hours', 'value' => (string) round(array_sum(array_column($rows, 'hours')), 1)], ['label' => 'Tickets', 'value' => (string) array_sum(array_column($rows, 'tickets'))]],
            'columns' => $this->cols(['started' => 'Started', 'ended' => 'Ended', 'hours' => 'Hours', 'started_by' => 'Started by', 'ended_by' => 'Ended by', 'screen' => 'Screen', 'tickets' => 'Tickets', 'batches' => 'Batches made', 'wasted_qty' => 'Wasted qty']), 'rows' => $rows];
    }

    private function r_production(Carbon $a, Carbon $b): array
    {
        $names = $this->names();
        $g = [];
        foreach (DB::table('kds_batches')->whereBetween('produced_at', [$a, $b])->get() as $x) {
            $k = $x->name.'|'.$x->unit;
            $g[$k] ??= ['item' => $x->name, 'unit' => $x->unit, 'batches' => 0, 'qty' => 0.0, 'chefs' => []];
            $g[$k]['batches']++;
            $g[$k]['qty'] += (float) $x->qty;
            $g[$k]['chefs'][$names[$x->chef_id] ?? '—'] = true;
        }
        $rows = collect($g)->map(fn ($v) => ['item' => $v['item'], 'unit' => $v['unit'], 'batches' => $v['batches'], 'qty' => round($v['qty'], 3), 'avg_batch' => round($v['qty'] / $v['batches'], 3), 'chefs' => implode(', ', array_keys($v['chefs']))])->sortByDesc('qty')->values()->all();

        return ['tiles' => [['label' => 'Items produced', 'value' => (string) count($rows)], ['label' => 'Batches', 'value' => (string) array_sum(array_column($rows, 'batches'))]],
            'columns' => $this->cols(['item' => 'Prepared item', 'unit' => 'Unit', 'batches' => 'Batches', 'qty' => 'Quantity', 'avg_batch' => 'Average batch', 'chefs' => 'Made by']), 'rows' => $rows];
    }

    /** Everything thrown away: batches (expired or written off) and storage-control dishes (written off, expired). */
    private function waste(Carbon $a, Carbon $b): array
    {
        $names = $this->names();
        $rows = [];
        $batch = DB::table('kds_batch_movements as m')->join('kds_batches as k', 'k.id', '=', 'm.batch_id')->where('m.type', 'wasted')->whereBetween('m.created_at', [$a, $b])->get(['m.created_at', 'm.qty', 'm.reason', 'm.staff_id', 'k.name', 'k.unit', 'k.batch_no']);
        foreach ($batch as $m) {
            $rows[] = ['at' => $m->created_at, 'source' => 'Prepared batch', 'item' => $m->name, 'ref' => $m->batch_no, 'qty' => round((float) $m->qty, 3), 'unit' => $m->unit, 'reason' => $m->reason ?: 'written off', 'by' => $names[$m->staff_id] ?? 'System'];
        }
        if (Schema::hasTable('shelf_events')) {
            $items = DB::table('items')->pluck('name', 'id');
            foreach (DB::table('shelf_events')->whereIn('type', ['writeoff', 'writeoff_all'])->whereBetween('created_at', [$a, $b])->get() as $e) {
                $rows[] = ['at' => $e->created_at, 'source' => 'Storage control', 'item' => $items[$e->item_id] ?? ('Item '.$e->item_id), 'ref' => '', 'qty' => (float) $e->qty, 'unit' => 'portions', 'reason' => $e->reason ?? $e->type, 'by' => $names[$e->staff_id] ?? 'System'];
            }
        }
        usort($rows, fn ($x, $y) => strcmp((string) $y['at'], (string) $x['at']));

        return $rows;
    }

    private function r_writeoffs(Carbon $a, Carbon $b): array
    {
        $rows = $this->waste($a, $b);

        return ['tiles' => [['label' => 'Write-offs', 'value' => (string) count($rows)]],
            'columns' => $this->cols(['at' => 'When', 'source' => 'Source', 'item' => 'Item', 'ref' => 'Batch', 'qty' => 'Qty', 'unit' => 'Unit', 'reason' => 'Reason', 'by' => 'By']), 'rows' => $rows];
    }

    private function r_wastage(Carbon $a, Carbon $b): array
    {
        $g = [];
        foreach ($this->waste($a, $b) as $x) {
            $k = $x['item'].'|'.$x['reason'];
            $g[$k] ??= ['item' => $x['item'], 'reason' => $x['reason'], 'unit' => $x['unit'], 'times' => 0, 'qty' => 0.0];
            $g[$k]['times']++;
            $g[$k]['qty'] += $x['qty'];
        }
        $rows = collect($g)->map(fn ($v) => $v + ['qty_r' => 0])->map(fn ($v) => ['item' => $v['item'], 'reason' => $v['reason'], 'times' => $v['times'], 'qty' => round($v['qty'], 3), 'unit' => $v['unit']])->sortByDesc('qty')->values()->all();
        $made = (float) DB::table('kds_batches')->whereBetween('produced_at', [$a, $b])->sum('qty');
        $wasted = (float) DB::table('kds_batch_movements')->where('type', 'wasted')->whereBetween('created_at', [$a, $b])->sum('qty');

        return ['tiles' => [['label' => 'Wasted lines', 'value' => (string) array_sum(array_column($rows, 'times'))], ['label' => 'Batch waste, % of made', 'value' => $made > 0 ? round($wasted / $made * 100, 1).'%' : '—']],
            'columns' => $this->cols(['item' => 'Item', 'reason' => 'Reason', 'times' => 'Times', 'qty' => 'Quantity', 'unit' => 'Unit']), 'rows' => $rows];
    }

    private function r_batch(Carbon $a, Carbon $b): array
    {
        $names = $this->names();
        $rows = [];
        foreach (DB::table('kds_batches')->whereBetween('produced_at', [$a, $b])->orderByDesc('produced_at')->get() as $x) {
            $used = (float) DB::table('kds_batch_movements')->where('batch_id', $x->id)->where('type', 'used')->sum('qty');
            $wasted = (float) DB::table('kds_batch_movements')->where('batch_id', $x->id)->where('type', 'wasted')->sum('qty');
            $rows[] = ['batch_no' => $x->batch_no, 'item' => $x->name, 'produced' => $x->produced_at, 'chef' => $names[$x->chef_id] ?? '', 'qty' => (float) $x->qty, 'used' => round($used, 3), 'wasted' => round($wasted, 3), 'remaining' => (float) $x->remaining, 'unit' => $x->unit, 'expires' => $x->expires_at, 'status' => $x->status];
        }

        return ['tiles' => [['label' => 'Batches', 'value' => (string) count($rows)], ['label' => 'Expired or wasted', 'value' => (string) count(array_filter($rows, fn ($r) => in_array($r['status'], ['expired', 'wasted'], true)))]],
            'columns' => $this->cols(['batch_no' => 'Batch', 'item' => 'Item', 'produced' => 'Made', 'chef' => 'Chef', 'qty' => 'Qty', 'used' => 'Used', 'wasted' => 'Wasted', 'remaining' => 'Left', 'unit' => 'Unit', 'expires' => 'Expires', 'status' => 'Status']), 'rows' => $rows];
    }

    private function r_prep_times(Carbon $a, Carbon $b): array
    {
        $names = $this->names();
        $t = $this->tickets($a, $b);
        $rows = array_map(fn ($x) => ['ready_at' => $x['at'], 'order' => $x['order_id'] ?? $x['ticket_id'] ?? '', 'station' => $x['station'] ?? 'Kitchen', 'chef' => $names[$x['preparing_by'] ?? $x['staff_id'] ?? 0] ?? '', 'wait' => self::dur($x['wait_sec'] ?? null),
            'prep' => self::dur($x['prep_sec'] ?? null), 'standard' => self::dur($x['sopt_sec'] ?? null), 'vs_standard' => ($x['sopt_sec'] ?? 0) > 0 ? round(($x['prep_sec'] ?? 0) / $x['sopt_sec'] * 100).'%' : '', 'class' => str_replace('_', ' ', (string) ($x['class_strict'] ?? ''))], $t);
        $n = max(1, count($t));

        return ['tiles' => [['label' => 'Tickets', 'value' => (string) count($t)], ['label' => 'Avg prep', 'value' => $t ? self::dur(array_sum(array_column($t, 'prep_sec')) / $n) : '—'], ['label' => 'Avg wait', 'value' => $t ? self::dur(array_sum(array_column($t, 'wait_sec')) / $n) : '—'],
            ['label' => 'On time', 'value' => $t ? round(count(array_filter($t, [self::class, 'on'])) / $n * 100).'%' : '—']],
            'columns' => $this->cols(['ready_at' => 'Ready at', 'order' => 'Order', 'station' => 'Station', 'chef' => 'Chef', 'wait' => 'Wait', 'prep' => 'Prep', 'standard' => 'Standard', 'vs_standard' => 'vs standard', 'class' => 'Result']), 'rows' => $rows];
    }

    private function r_prep_by_chef(Carbon $a, Carbon $b): array
    {
        $names = $this->names();
        $g = [];
        foreach ($this->tickets($a, $b) as $x) {
            $id = $x['preparing_by'] ?? $x['staff_id'] ?? 0;
            $g[$id]['n'] = ($g[$id]['n'] ?? 0) + 1;
            $g[$id]['prep'] = ($g[$id]['prep'] ?? 0) + (int) ($x['prep_sec'] ?? 0);
            $g[$id]['ratio'] = ($g[$id]['ratio'] ?? 0) + ((int) ($x['prep_sec'] ?? 0)) / max(1, (int) ($x['sopt_sec'] ?? 0));
            $g[$id]['on'] = ($g[$id]['on'] ?? 0) + (self::on($x) ? 1 : 0);
            $g[$id]['busy'] = ($g[$id]['busy'] ?? 0) + (in_array($x['load_level'] ?? 'normal', ['busy', 'high', 'peak', 'very_busy'], true) ? 1 : 0);
        }
        $rows = collect($g)->map(fn ($v, $id) => ['chef' => $names[$id] ?? 'Unassigned', 'tickets' => $v['n'], 'avg_prep' => self::dur($v['prep'] / $v['n']), 'vs_standard' => round($v['ratio'] / $v['n'] * 100).'%', 'on_time' => round($v['on'] / $v['n'] * 100).'%', 'busy_service' => round($v['busy'] / $v['n'] * 100).'%'])
            ->sortByDesc('tickets')->values()->all();

        return ['tiles' => [['label' => 'Chefs', 'value' => (string) count($rows)]], 'note' => 'Read with the busy-service share: a chef on the busiest shifts is not slower, the kitchen was loaded. Not a speed ranking.',
            'columns' => $this->cols(['chef' => 'Chef', 'tickets' => 'Tickets', 'avg_prep' => 'Average prep', 'vs_standard' => 'vs standard', 'on_time' => 'On time', 'busy_service' => 'Tickets in busy service']), 'rows' => $rows];
    }

    private function r_efficiency(Carbon $a, Carbon $b): array
    {
        $g = [];
        foreach ($this->tickets($a, $b) as $x) {
            $d = substr((string) $x['at'], 0, 10);
            $g[$d]['n'] = ($g[$d]['n'] ?? 0) + 1;
            $g[$d]['on'] = ($g[$d]['on'] ?? 0) + (self::on($x) ? 1 : 0);
            $g[$d]['wait'] = ($g[$d]['wait'] ?? 0) + (int) ($x['wait_sec'] ?? 0);
            $g[$d]['prep'] = ($g[$d]['prep'] ?? 0) + (int) ($x['prep_sec'] ?? 0);
            $g[$d]['ratio'] = ($g[$d]['ratio'] ?? 0) + ((int) ($x['prep_sec'] ?? 0)) / max(1, (int) ($x['sopt_sec'] ?? 0));
            $g[$d]['late'] = ($g[$d]['late'] ?? 0) + (in_array($x['class_strict'] ?? '', ['very_late', 'very_very_late'], true) ? 1 : 0);
        }
        ksort($g);
        $rows = collect($g)->map(fn ($v, $d) => ['date' => $d, 'tickets' => $v['n'], 'on_time' => round($v['on'] / $v['n'] * 100), 'very_late' => $v['late'], 'avg_wait' => self::dur($v['wait'] / $v['n']), 'avg_prep' => self::dur($v['prep'] / $v['n']), 'vs_standard' => round($v['ratio'] / $v['n'] * 100)])->values()->all();
        $n = array_sum(array_column($rows, 'tickets'));
        $on = $n ? round(array_sum(array_map(fn ($r) => $r['on_time'] * $r['tickets'], $rows)) / $n) : null;

        return ['tiles' => [['label' => 'Tickets', 'value' => (string) $n], ['label' => 'On time', 'value' => $on === null ? '—' : $on.'%']],
            'columns' => $this->cols(['date' => 'Day', 'tickets' => 'Tickets', 'on_time' => 'On time %', 'very_late' => 'Very late', 'avg_wait' => 'Average wait', 'avg_prep' => 'Average prep', 'vs_standard' => 'Prep vs standard %']), 'rows' => $rows];
    }

    /** @param array<string, string> $m */
    private function cols(array $m): array
    {
        return array_map(fn ($k, $l) => ['k' => $k, 'label' => $l], array_keys($m), $m);
    }
}

<?php

namespace App\Services\Kds\Board;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The inventory information board: read-only, open to everyone on the screen. Movements, shelf life, storage and where waste comes from.
 * The one transaction on this screen (making a batch) goes through the POS; nothing here writes.
 */
class InfoBoard
{
    public function batches(): array
    {
        $now = now();
        $pct = (int) (json_decode((string) DB::table('kds_settings')->where('key', 'kitchen')->value('value'), true)['expiring_pct'] ?? 20);
        $rows = DB::table('kds_batches')->whereIn('status', ['fresh', 'expiring'])->orWhere(fn ($q) => $q->where('status', 'expired')->where('expires_at', '>=', $now->copy()->subHours(12)))->orderBy('expires_at')->get();
        $chefs = DB::table('staff')->whereIn('id', $rows->pluck('chef_id')->filter())->pluck('name', 'id');
        $stores = DB::table('kds_storages')->pluck('name', 'id');

        return $rows->map(function ($b) use ($now, $chefs, $stores, $pct) {
            $left = Carbon::parse($b->expires_at)->timestamp - $now->timestamp;
            $life = max(1, (int) $b->shelf_life_sec);
            $status = $b->status === 'expired' || $left <= 0 ? 'expired' : ($left < $life * $pct / 100 ? 'expiring' : 'fresh');

            return ['id' => $b->id, 'batch_no' => $b->batch_no, 'name' => $b->name, 'qty' => (float) $b->qty, 'remaining' => (float) $b->remaining, 'unit' => $b->unit, 'status' => $status,
                'produced_at' => Carbon::parse($b->produced_at)->toIso8601String(), 'expires_at' => Carbon::parse($b->expires_at)->toIso8601String(), 'seconds_left' => $left,
                'life_left_pct' => max(0, min(100, round($left / $life * 100))), 'shelf_life_sec' => $life, 'chef' => $chefs[$b->chef_id] ?? null, 'storage' => $stores[$b->storage_id] ?? null];
        })->values()->all();
    }

    public function prepItems(): array
    {
        $latest = DB::table('kds_batches')->selectRaw('prep_item_id, max(produced_at) as last_at')->groupBy('prep_item_id')->pluck('last_at', 'prep_item_id');
        $onHand = DB::table('kds_batches')->whereIn('status', ['fresh', 'expiring'])->selectRaw('prep_item_id, sum(remaining) as q')->groupBy('prep_item_id')->pluck('q', 'prep_item_id');
        $stores = DB::table('kds_storages')->pluck('name', 'id');

        return DB::table('kds_prep_items')->where('is_active', true)->orderBy('name')->get()->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'unit' => $p->unit, 'batch_qty' => (float) $p->batch_qty,
            'shelf_life_min' => (int) round($p->shelf_life_sec / 60), 'storage' => $stores[$p->storage_id] ?? null, 'steps' => json_decode((string) $p->steps, true) ?: [],
            'on_hand' => round((float) ($onHand[$p->id] ?? 0), 3), 'last_made' => isset($latest[$p->id]) ? Carbon::parse($latest[$p->id])->toIso8601String() : null])->all();
    }

    public function movements(int $limit = 40): array
    {
        $rows = DB::table('kds_batch_movements as m')->join('kds_batches as b', 'b.id', '=', 'm.batch_id')->orderByDesc('m.id')->limit($limit)->get(['m.type', 'm.qty', 'm.reason', 'm.staff_id', 'm.created_at', 'b.batch_no', 'b.name', 'b.unit']);
        $who = DB::table('staff')->whereIn('id', $rows->pluck('staff_id')->filter())->pluck('name', 'id');

        return $rows->map(fn ($m) => ['type' => $m->type, 'qty' => (float) $m->qty, 'unit' => $m->unit, 'reason' => $m->reason, 'name' => $m->name, 'batch_no' => $m->batch_no, 'by' => $who[$m->staff_id] ?? null, 'at' => Carbon::parse($m->created_at)->toIso8601String()])->all();
    }

    public function storages(): array
    {
        $out = [];
        foreach (DB::table('kds_storages')->where('is_active', true)->orderBy('id')->get() as $s) {
            $logs = DB::table('kds_temp_logs')->where('storage_id', $s->id)->where('logged_at', '>=', now()->subDays(3))->orderBy('logged_at')->get(['temp_c', 'in_range', 'logged_at']);
            $last = $logs->last();
            $out[] = ['id' => $s->id, 'name' => $s->name, 'kind' => $s->kind, 'min_c' => $s->min_c !== null ? (float) $s->min_c : null, 'max_c' => $s->max_c !== null ? (float) $s->max_c : null,
                'last_c' => $last ? (float) $last->temp_c : null, 'last_in_range' => $last ? (bool) $last->in_range : null, 'last_at' => $last ? Carbon::parse($last->logged_at)->toIso8601String() : null,
                'series' => $logs->map(fn ($l) => (float) $l->temp_c)->values()->all(), 'batches' => (int) DB::table('kds_batches')->where('storage_id', $s->id)->whereIn('status', ['fresh', 'expiring'])->count()];
        }

        return $out;
    }

    /** Production and waste per day for the last 7 days, and waste by reason. */
    public function flows(): array
    {
        $from = now()->subDays(6)->startOfDay();
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[$from->copy()->addDays($i)->toDateString()] = ['produced' => 0.0, 'wasted' => 0.0, 'used' => 0.0];
        }
        $reason = [];
        foreach (DB::table('kds_batch_movements')->where('created_at', '>=', $from)->get(['type', 'qty', 'reason', 'created_at']) as $m) {
            $d = Carbon::parse($m->created_at)->toDateString();
            $t = ['produced' => 'produced', 'wasted' => 'wasted', 'used' => 'used'][$m->type] ?? null;
            if ($t && isset($days[$d])) {
                $days[$d][$t] += (float) $m->qty;
            }
            if ($m->type === 'wasted') {
                $k = $m->reason ?: 'other';
                $reason[$k] = ($reason[$k] ?? 0) + (float) $m->qty;
            }
        }
        arsort($reason);

        return ['days' => collect($days)->map(fn ($v, $d) => ['date' => $d] + array_map(fn ($x) => round($x, 2), $v))->values()->all(), 'waste_by_reason' => collect($reason)->map(fn ($q, $r) => ['reason' => $r, 'qty' => round($q, 2)])->values()->all()];
    }

    public function board(): array
    {
        $b = $this->batches();
        $count = fn (string $s) => count(array_filter($b, fn ($x) => $x['status'] === $s));
        $wasteToday = (float) DB::table('kds_batch_movements')->where('type', 'wasted')->where('created_at', '>=', now()->startOfDay())->sum('qty');

        return ['server_time' => now()->toIso8601String(), 'kpis' => ['fresh' => $count('fresh'), 'expiring' => $count('expiring'), 'expired' => $count('expired'), 'waste_today' => round($wasteToday, 2),
            'made_today' => (int) DB::table('kds_batches')->where('produced_at', '>=', now()->startOfDay())->count()],
            'batches' => $b, 'prep_items' => $this->prepItems(), 'movements' => $this->movements(), 'storages' => $this->storages(), 'flows' => $this->flows()];
    }
}

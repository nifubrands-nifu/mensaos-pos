<?php

namespace App\Services\Kds\Board;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The side panels of the live screen (guide section 7): heat map, station load, reservations. Read-only. */
class Live
{
    /** Items fired per dish in the last $min minutes against the window before it; the arrow is the velocity. */
    public function heat(int $min): array
    {
        $min = in_array($min, [15, 30, 60], true) ? $min : 30;
        $now = now();
        $cur = $this->fired($now->copy()->subMinutes($min), $now);
        $prev = $this->fired($now->copy()->subMinutes($min * 2), $now->copy()->subMinutes($min));
        $stock = DB::table('kds_batches')->whereIn('status', ['fresh', 'expiring'])->count();
        $tiles = [];
        foreach ($cur as $name => $c) {
            $p = $prev[$name] ?? 0;
            $v = $p > 0 ? ($c - $p) / $p : ($c > 0 ? 1.0 : 0.0);
            $tiles[] = ['name' => $name, 'count' => (int) $c, 'prev' => (int) $p, 'velocity' => round($v, 2), 'trend' => $v > 0.2 ? 'up' : ($v < -0.2 ? 'down' : 'flat')];
        }
        usort($tiles, fn ($a, $b) => $b['count'] <=> $a['count']);
        $counts = array_column($tiles, 'count');
        sort($counts);
        $q = fn (float $f) => $counts ? $counts[(int) min(count($counts) - 1, floor($f * count($counts)))] : 0;
        foreach ($tiles as &$t) {
            $t['quartile'] = $t['count'] >= $q(0.75) ? 4 : ($t['count'] >= $q(0.5) ? 3 : ($t['count'] >= $q(0.25) ? 2 : 1));
        }

        return ['window_min' => $min, 'tiles' => array_slice($tiles, 0, 24), 'batches_on_hand' => $stock];
    }

    private function fired(Carbon $from, Carbon $to): array
    {
        return DB::table('order_items')->whereNotNull('ticket_id')->where('is_modifier', false)->where('is_comment', false)->whereBetween('created_at', [$from, $to])
            ->selectRaw('name, sum(qty) as q')->groupBy('name')->pluck('q', 'name')->map(fn ($q) => (float) $q)->all();
    }

    /** Open items against what each station can cook at once, so overloads show before tickets go late. */
    public function stations(): array
    {
        $places = DB::table('production_places')->where('is_active', true)->get(['id', 'name', 'capacity'])->keyBy('id');
        $rows = DB::table('order_items as o')->leftJoin('items as i', 'i.id', '=', 'o.item_id')->whereNotNull('o.ticket_id')->whereIn('o.status', ['queued', 'cooking'])->where('o.is_modifier', false)->where('o.is_comment', false)
            ->selectRaw('coalesce(i.production_place_id, 0) as pid, sum(o.qty) as q')->groupBy('pid')->pluck('q', 'pid');
        $out = [];
        foreach ($rows as $pid => $q) {
            $cap = max(1, (int) ($places[$pid]->capacity ?? 2));
            $out[] = ['name' => $places[$pid]->name ?? 'Kitchen', 'open' => (float) $q, 'capacity' => $cap, 'load_pct' => (int) round($q / $cap * 100)];
        }
        foreach ($places as $p) {
            if (! isset($rows[$p->id])) {
                $out[] = ['name' => $p->name, 'open' => 0.0, 'capacity' => (int) $p->capacity, 'load_pct' => 0];
            }
        }
        usort($out, fn ($a, $b) => $b['load_pct'] <=> $a['load_pct']);

        return $out;
    }

    /** The next 60 minutes of bookings with party size, tables and how many pre-ordered items they carry. */
    public function reservations(): array
    {
        $now = now();
        $rows = DB::table('reservations')->where('kind', 'reservation')->whereIn('status', ['booked', 'seated'])->whereBetween('starts_at', [$now->copy()->subMinutes(20), $now->copy()->addMinutes(60)])->orderBy('starts_at')->get();
        $pre = DB::table('reservation_items')->whereIn('reservation_id', $rows->pluck('id'))->selectRaw('reservation_id, count(*) as n')->groupBy('reservation_id')->pluck('n', 'reservation_id');
        $labels = DB::table('restaurant_tables')->pluck('label', 'id');

        return $rows->map(fn ($r) => ['id' => $r->id, 'at' => Carbon::parse($r->starts_at)->toIso8601String(), 'guests' => (int) $r->guests, 'name' => $r->customer_name, 'status' => $r->status === 'seated' ? 'arrived' : (Carbon::parse($r->starts_at)->lt($now) ? 'running late' : 'confirmed'),
            'tables' => collect(json_decode((string) $r->table_ids, true) ?: [])->map(fn ($id) => $labels[$id] ?? $id)->implode(', '), 'preorders' => (int) ($pre[$r->id] ?? 0)])->all();
    }

    public function panels(int $min): array
    {
        return ['heat' => $this->heat($min), 'stations' => $this->stations(), 'reservations' => $this->reservations()];
    }
}

<?php

namespace App\Services\Kds;

use Illuminate\Support\Facades\DB;

/**
 * Kitchen Load Index (guide section 5): KLI = 100 x (w_o x orders + w_t x occupancy + w_g x guests + w_i x open_items),
 * each term capped at 1 against the venue maximum. A new level must hold for hold_min minutes before it becomes active.
 */
class Load
{
    public const LEVELS = ['low', 'normal', 'high', 'extreme'];

    /** @return array{kli: int, terms: array<string, float>, raw: array<string, float>} */
    public function kli(?array $cfg = null): array
    {
        $k = ($cfg ?? KdsSettings::get())['kli'];
        $raw = [
            'orders' => (float) DB::table('print_jobs')->where('kind', 'kitchen')->where('created_at', '>=', now()->subMinutes($k['window_min']))->count(),
            'occupancy' => $this->occupancy(),
            'guests' => (float) DB::table('orders')->where('status', 'open')->sum('guest_count'),
            'open_items' => (float) DB::table('order_items')->whereNotNull('ticket_id')->whereIn('status', ['queued', 'cooking'])->where('is_modifier', false)->where('is_comment', false)->count(),
        ];
        $terms = [];
        foreach ($raw as $name => $v) {
            $terms[$name] = min(1.0, $v / max(0.0001, (float) $k['max'][$name]));
        }
        [$wo, $wt, $wg, $wi] = $k['weights'];

        return ['kli' => (int) round(100 * ($wo * $terms['orders'] + $wt * $terms['occupancy'] + $wg * $terms['guests'] + $wi * $terms['open_items'])), 'terms' => $terms, 'raw' => $raw];
    }

    private function occupancy(): float
    {
        $total = (int) DB::table('restaurant_tables')->count();

        return $total ? min(1.0, DB::table('orders')->where('status', 'open')->whereNotNull('table_id')->distinct()->count('table_id') / $total) : 0.0;
    }

    public function levelFor(int $kli, ?array $cfg = null): string
    {
        $l = ($cfg ?? KdsSettings::get())['kli']['levels'];

        return $kli < $l[0] ? 'low' : ($kli < $l[1] ? 'normal' : ($kli <= $l[2] ? 'high' : 'extreme'));
    }

    public function multiplier(string $level, ?array $cfg = null): float
    {
        return (float) (($cfg ?? KdsSettings::get())['kli']['multipliers'][array_search($level, self::LEVELS, true)] ?? 1.0);
    }

    /** The level in force. Called every minute by the scheduler and lazily by the board; applies the hold rule and logs a sample. */
    public function tick(): array
    {
        $cfg = KdsSettings::get();
        $m = $this->kli($cfg);
        $now = now();
        $st = json_decode((string) DB::table('kds_settings')->where('key', 'load_state')->value('value'), true) ?: ['level' => 'low', 'pending' => null, 'pending_since' => null];
        $want = $this->levelFor($m['kli'], $cfg);
        if ($want === $st['level']) {
            $st['pending'] = $st['pending_since'] = null;
        } elseif ($st['pending'] !== $want) {
            $st['pending'] = $want;
            $st['pending_since'] = $now->toIso8601String();
        } elseif ($now->diffInMinutes(\Illuminate\Support\Carbon::parse($st['pending_since'])) >= $cfg['kli']['hold_min']) {
            $st = ['level' => $want, 'pending' => null, 'pending_since' => null];
        }
        DB::table('kds_settings')->updateOrInsert(['key' => 'load_state'], ['value' => json_encode($st), 'updated_at' => $now]);
        $last = DB::table('kds_load_log')->orderByDesc('id')->first();
        if (! $last || \Illuminate\Support\Carbon::parse($last->at)->lte($now->copy()->subSeconds(50))) {
            DB::table('kds_load_log')->insert(['at' => $now, 'kli' => $m['kli'], 'level' => $st['level'], 'open_items' => (int) $m['raw']['open_items']]);
            DB::table('kds_load_log')->where('at', '<', $now->copy()->subDays(35))->delete();
        }

        return ['kli' => $m['kli'], 'level' => $st['level'], 'multiplier' => $this->multiplier($st['level'], $cfg), 'pending' => $st['pending'], 'terms' => $m['terms']];
    }

    /** The level in force without moving the state on (used when stamping a ticket at fire time). */
    public function current(): array
    {
        $st = json_decode((string) DB::table('kds_settings')->where('key', 'load_state')->value('value'), true) ?: ['level' => 'low'];

        return ['level' => $st['level'], 'multiplier' => $this->multiplier($st['level'])];
    }
}

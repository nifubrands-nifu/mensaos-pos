<?php

namespace App\Services\Kds\Board;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Visual reports (guide section 10). The KDS shows graphs only; detailed and exportable reports belong to the Back Office and the main POS.
 * Everything comes from the classified ticket events the POS stamps at Ready. Chef metrics show the chef and a manager only, with load context.
 */
class Reports
{
    private const MIN_SAMPLE = 10;

    /** @return list<array<string, mixed>> ticket.ready payloads (+ at, staff_id) for the last $days days */
    private function tickets(int $days): array
    {
        $out = [];
        DB::table('kds_events')->where('type', 'ticket.ready')->where('created_at', '>=', now()->subDays($days))->orderBy('id')->chunk(500, function ($rows) use (&$out) {
            foreach ($rows as $r) {
                $p = json_decode((string) $r->payload, true) ?: [];
                $out[] = $p + ['at' => $r->created_at, 'staff_id' => $r->staff_id];
            }
        });

        return $out;
    }

    public function build(int $days = 14): array
    {
        $days = max(1, min(60, $days));
        $t = $this->tickets($days);
        $names = DB::table('staff')->pluck('name', 'id');

        // wait by hour (new -> preparing), with the peak hours marked
        $hour = array_fill(0, 24, ['n' => 0, 'wait' => 0, 'prep' => 0]);
        foreach ($t as $x) {
            $h = (int) Carbon::parse($x['at'])->format('G');
            $hour[$h]['n']++;
            $hour[$h]['wait'] += (int) ($x['wait_sec'] ?? 0);
            $hour[$h]['prep'] += (int) ($x['prep_sec'] ?? 0);
        }
        $maxN = max(1, max(array_column($hour, 'n')));
        $byHour = [];
        foreach ($hour as $h => $v) {
            if ($v['n'] > 0) {
                $byHour[] = ['hour' => $h, 'tickets' => $v['n'], 'avg_wait_sec' => (int) round($v['wait'] / $v['n']), 'avg_prep_sec' => (int) round($v['prep'] / $v['n']), 'peak' => $v['n'] >= $maxN * 0.7];
            }
        }

        // prep against SOPT by station
        $st = [];
        foreach ($t as $x) {
            $k = $x['station'] ?? 'Kitchen';
            $sopt = max(1, (int) ($x['sopt_sec'] ?? 0));
            $st[$k]['n'] = ($st[$k]['n'] ?? 0) + 1;
            $st[$k]['ratio'] = ($st[$k]['ratio'] ?? 0) + ((int) ($x['prep_sec'] ?? 0)) / $sopt;
            $st[$k]['on'] = ($st[$k]['on'] ?? 0) + (in_array($x['class_strict'] ?? '', ['early', 'on_time'], true) ? 1 : 0);
        }
        $byStation = collect($st)->map(fn ($v, $k) => ['station' => $k, 'tickets' => $v['n'], 'avg_ratio_pct' => (int) round($v['ratio'] / $v['n'] * 100), 'on_time_pct' => (int) round($v['on'] / $v['n'] * 100)])->values()->all();

        // class mix, strict for reports
        $mix = ['early' => 0, 'on_time' => 0, 'late' => 0, 'very_late' => 0, 'very_very_late' => 0];
        foreach ($t as $x) {
            isset($mix[$x['class_strict'] ?? '']) && $mix[$x['class_strict']]++;
        }
        $total = max(1, array_sum($mix));

        // kitchen efficiency split by load level
        $lv = [];
        foreach ($t as $x) {
            $k = $x['load_level'] ?? 'normal';
            $lv[$k]['n'] = ($lv[$k]['n'] ?? 0) + 1;
            $lv[$k]['on'] = ($lv[$k]['on'] ?? 0) + (in_array($x['class_strict'] ?? '', ['early', 'on_time'], true) ? 1 : 0);
            $lv[$k]['ratio'] = ($lv[$k]['ratio'] ?? 0) + ((int) ($x['prep_sec'] ?? 0)) / max(1, (int) ($x['sopt_sec'] ?? 1));
        }
        $efficiency = collect($lv)->map(fn ($v, $k) => ['level' => $k, 'tickets' => $v['n'], 'on_time_pct' => (int) round($v['on'] / $v['n'] * 100), 'avg_ratio_pct' => (int) round($v['ratio'] / $v['n'] * 100)])->values()->all();

        // chef metrics: with load context, a minimum sample, and never ranked on raw speed
        $chef = [];
        foreach ($t as $x) {
            $id = $x['staff_id'] ?? 0;
            $high = in_array($x['load_level'] ?? '', ['high', 'extreme'], true);
            $chef[$id]['n'] = ($chef[$id]['n'] ?? 0) + 1;
            $chef[$id]['ratio'] = ($chef[$id]['ratio'] ?? 0) + ((int) ($x['prep_sec'] ?? 0)) / max(1, (int) ($x['sopt_sec'] ?? 1));
            $chef[$id]['high'] = ($chef[$id]['high'] ?? 0) + ($high ? 1 : 0);
        }
        $chefs = collect($chef)->filter(fn ($v) => $v['n'] >= self::MIN_SAMPLE)->map(fn ($v, $id) => ['chef' => $names[$id] ?? 'Chef', 'tickets' => $v['n'], 'avg_ratio_pct' => (int) round($v['ratio'] / $v['n'] * 100), 'busy_share_pct' => (int) round($v['high'] / $v['n'] * 100)])
            ->sortBy('chef')->values()->all();

        // load timeline
        $load = DB::table('kds_load_log')->where('at', '>=', now()->subHours(12))->orderBy('at')->get(['at', 'kli', 'level'])->map(fn ($r) => ['at' => Carbon::parse($r->at)->toIso8601String(), 'kli' => (int) $r->kli, 'level' => $r->level])->all();

        // wastage summary and what is about to expire
        $waste = DB::table('kds_batch_movements')->where('type', 'wasted')->where('created_at', '>=', now()->subDays($days))->selectRaw('coalesce(reason, \'other\') as r, sum(qty) as q')->groupBy('r')->pluck('q', 'r');
        $produced = (float) DB::table('kds_batch_movements')->where('type', 'produced')->where('created_at', '>=', now()->subDays($days))->sum('qty');

        // dishes with no standard (the setup checklist)
        $missing = DB::table('items as i')->leftJoin('kds_dish_groups as g', 'g.id', '=', 'i.kds_group_id')->whereNull('i.sdpt_override_sec')->where(fn ($q) => $q->whereNull('g.sdpt_sec'))->orderBy('i.name')->limit(60)->pluck('i.name')->all();

        return ['days' => $days, 'tickets' => count($t), 'by_hour' => $byHour, 'by_station' => $byStation, 'class_mix' => collect($mix)->map(fn ($n, $k) => ['class' => $k, 'count' => $n, 'pct' => (int) round($n / $total * 100)])->values()->all(),
            'efficiency' => $efficiency, 'chefs' => $chefs, 'min_sample' => self::MIN_SAMPLE, 'load' => $load, 'waste' => ['by_reason' => collect($waste)->map(fn ($q, $r) => ['reason' => $r, 'qty' => round((float) $q, 2)])->values()->all(),
            'waste_pct_of_produced' => $produced > 0 ? round(array_sum($waste->all()) / $produced * 100, 1) : 0], 'unstandardized' => $missing, 'food_cost' => null];
    }
}

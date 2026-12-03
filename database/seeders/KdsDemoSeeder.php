<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demo data for the KDS: dish groups with standards, prep items, batches at every stage of their shelf life, their movements,
 * storage temperatures, and a few weeks of classified tickets, so every board and graph has something to show.
 */
class KdsDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('kds_batches') || DB::table('kds_prep_items')->exists()) {
            return;
        }
        $now = now();
        $chefs = DB::table('staff')->where('is_active', true)->whereIn('id', DB::table('staff_permissions')->where('permission_code', 'KITCHEN_COOK')->pluck('staff_id'))->pluck('id')->all() ?: [null];
        $st = DB::table('kds_storages')->pluck('id', 'name');
        foreach ([['Starters and salads', 480], ['Mains and grill', 900], ['Desserts', 420]] as [$n, $s]) {
            DB::table('kds_dish_groups')->insert(['name' => $n, 'sdpt_sec' => $s, 'created_at' => $now, 'updated_at' => $now]);
        }

        // [name, unit, usual qty, shelf life minutes, storage]
        $prep = [['Caesar salad mix', 'kg', 3, 360, 'Prep fridge'], ['Garden salad mix', 'kg', 4, 300, 'Prep fridge'], ['Marinated ribs', 'kg', 8, 2880, 'Walk-in chiller'], ['Tomato sauce', 'l', 10, 4320, 'Walk-in chiller'],
            ['Cooked rice', 'kg', 6, 240, 'Prep fridge'], ['Chicken marinade', 'l', 5, 1440, 'Walk-in chiller'], ['Beef stock', 'l', 15, 5760, 'Walk-in chiller'], ['Cake sponge', 'pc', 12, 2880, 'Walk-in chiller'], ['Mango puree', 'l', 4, 1440, 'Freezer']];
        $ids = [];
        foreach ($prep as [$n, $u, $q, $m, $s]) {
            $ids[$n] = DB::table('kds_prep_items')->insertGetId(['name' => $n, 'unit' => $u, 'batch_qty' => $q, 'shelf_life_sec' => $m * 60, 'storage_id' => $st[$s] ?? null, 'is_active' => true,
                'steps' => json_encode([['text' => 'Wash and weigh the ingredients'], ['text' => 'Prepare as per the recipe card'], ['text' => 'Chill below 5 C within 90 minutes', 'ccp' => true], ['text' => 'Label with batch number and expiry']]), 'created_at' => $now, 'updated_at' => $now]);
        }
        // batches: how long ago each was made, against its shelf life, so some are fresh, some expiring, some just expired and written off
        $n = 0;
        foreach ([['Caesar salad mix', 90, 3], ['Garden salad mix', 200, 4], ['Garden salad mix', 330, 4], ['Cooked rice', 215, 6], ['Marinated ribs', 600, 8], ['Marinated ribs', 2700, 8], ['Tomato sauce', 300, 10], ['Tomato sauce', 4400, 10],
            ['Chicken marinade', 400, 5], ['Beef stock', 1200, 15], ['Cake sponge', 700, 12], ['Mango puree', 100, 4], ['Caesar salad mix', 420, 3], ['Cooked rice', 260, 6]] as [$name, $agoMin, $qty]) {
            $row = collect($prep)->firstWhere(0, $name);
            $made = $now->copy()->subMinutes($agoMin);
            $exp = $made->copy()->addMinutes($row[3]);
            $expired = $exp->lte($now);
            $used = $expired ? 0 : round($qty * (0.15 + 0.1 * ($n % 4)), 3);
            $left = $expired ? 0 : round($qty - $used, 3);
            $id = DB::table('kds_batches')->insertGetId(['batch_no' => 'B-'.$made->format('ymd').'-'.str_pad((string) (++$n), 3, '0', STR_PAD_LEFT), 'prep_item_id' => $ids[$name], 'name' => $name, 'qty' => $qty, 'remaining' => $left, 'unit' => $row[1],
                'produced_at' => $made, 'shelf_life_sec' => $row[3] * 60, 'expires_at' => $exp, 'chef_id' => $chefs[$n % count($chefs)], 'storage_id' => $st[$row[4]] ?? null,
                'status' => $expired ? 'expired' : ($exp->diffInSeconds($now) < $row[3] * 60 * 0.2 ? 'expiring' : 'fresh'), 'created_at' => $made, 'updated_at' => $now]);
            DB::table('kds_batch_movements')->insert(['batch_id' => $id, 'type' => 'produced', 'qty' => $qty, 'staff_id' => $chefs[$n % count($chefs)], 'created_at' => $made]);
            if ($used > 0) {
                DB::table('kds_batch_movements')->insert(['batch_id' => $id, 'type' => 'used', 'qty' => $used, 'reason' => 'service', 'staff_id' => $chefs[$n % count($chefs)], 'created_at' => $made->copy()->addMinutes(min($agoMin - 1, 45))]);
            }
            if ($expired) {
                DB::table('kds_batch_movements')->insert(['batch_id' => $id, 'type' => 'wasted', 'qty' => $qty, 'reason' => 'expired', 'created_at' => $exp]);
            }
        }
        // storage temperature checks over the last two days; one reading out of range
        foreach (DB::table('kds_storages')->whereNotNull('max_c')->get() as $s) {
            for ($h = 48; $h >= 0; $h -= 6) {
                $mid = ((float) $s->min_c + (float) $s->max_c) / 2;
                $t = round($mid + (($h * 7 + $s->id) % 5 - 2) * 0.6, 1);
                if ($h === 12 && $s->name === 'Prep fridge') {
                    $t = 7.4;
                }
                DB::table('kds_temp_logs')->insert(['storage_id' => $s->id, 'temp_c' => $t, 'in_range' => $t >= (float) $s->min_c && $t <= (float) $s->max_c, 'staff_id' => $chefs[0], 'logged_at' => $now->copy()->subHours($h)]);
            }
        }
        // classified tickets over 21 days so wait, prep and class graphs have a history (ticket ids are not real print jobs: kds_events carry them)
        mt_srand(11);
        for ($d = 21; $d >= 1; $d--) {
            foreach ([12, 13, 14, 19, 20, 21] as $hr) {
                $count = in_array($hr, [13, 20], true) ? mt_rand(5, 9) : mt_rand(2, 5);
                for ($i = 0; $i < $count; $i++) {
                    $sopt = mt_rand(480, 1200);
                    $load = in_array($hr, [13, 20], true) ? 1.15 : 1.0;
                    $prep = (int) ($sopt * (mt_rand(55, 160) / 100) * ($load > 1 ? 1.1 : 1));
                    $wait = mt_rand(20, in_array($hr, [13, 20], true) ? 260 : 120);
                    $pct = $prep / $sopt * 100;
                    $cls = $pct < 80 ? 'early' : ($pct <= 100 ? 'on_time' : ($pct <= 125 ? 'late' : ($pct <= 150 ? 'very_late' : 'very_very_late')));
                    $at = $now->copy()->subDays($d)->setTime($hr, mt_rand(0, 59));
                    DB::table('kds_events')->insert(['type' => 'ticket.ready', 'ticket_id' => null, 'staff_id' => $chefs[$i % count($chefs)], 'created_at' => $at,
                        'payload' => json_encode(['demo' => true, 'sopt_sec' => $sopt, 'prep_sec' => $prep, 'wait_sec' => $wait, 'class_strict' => $cls, 'class_adjusted' => $cls, 'load_level' => $load > 1 ? 'high' : 'normal', 'station' => ['Grill', 'Cold kitchen', 'Pastry'][$i % 3], 'reason' => in_array($cls, ['early', 'on_time'], true) ? null : 'grill_overloaded'])]);
                }
            }
        }
        // a load timeline for the last 6 hours
        for ($m = 360; $m >= 0; $m -= 10) {
            $t = $now->copy()->subMinutes($m);
            $kli = (int) max(5, min(98, 30 + 45 * sin(($t->hour * 60 + $t->minute) / 90) + mt_rand(-6, 6)));
            DB::table('kds_load_log')->insert(['at' => $t, 'kli' => $kli, 'level' => $kli < 30 ? 'low' : ($kli < 60 ? 'normal' : ($kli <= 85 ? 'high' : 'extreme')), 'open_items' => (int) ($kli / 4)]);
        }
    }
}

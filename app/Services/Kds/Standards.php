<?php

namespace App\Services\Kds;

use App\Models\OrderItem;
use Illuminate\Support\Facades\DB;

/** SKT / SDPT / SOPT (guide section 3). Stations cook in parallel, so SOPT is the critical path, not the sum. */
class Standards
{
    /** SDPT of one item: its own override, else its recipe's cooking time, else its dish group, else the kitchen SKT. */
    public function sdpt(object|array|null $item, ?array $cfg = null, ?array $groups = null, string $level = 'normal'): int
    {
        $cfg ??= KdsSettings::get();
        $item = (array) $item;
        $groups ??= DB::table('kds_dish_groups')->pluck('sdpt_sec', 'id')->all();

        // The recipe's cooking time (technology card, set in the back office): the peak time while the kitchen is busy, else the standard one.
        $peak = in_array($level, ['high', 'extreme'], true) ? ($item['recipe_cook_peak_sec'] ?? null) : null;
        $recipe = $peak ?: ($item['recipe_cook_sec'] ?? null);

        return (int) ($item['sdpt_override_sec'] ?? null ?: $recipe ?: ($groups[$item['kds_group_id'] ?? 0] ?? null) ?: $cfg['skt_sec']);
    }

    /** True when the dish has a standard of its own or from its group (the checklist of dishes without one uses this). */
    public function isStandardized(object|array $item): bool
    {
        $item = (array) $item;

        return ! empty($item['sdpt_override_sec']) || ! empty($item['recipe_cook_sec']) || ! empty(DB::table('kds_dish_groups')->where('id', $item['kds_group_id'] ?? 0)->whereNotNull('sdpt_sec')->value('id'));
    }

    /** @return array{sopt_sec: int, stations: array<int, int>} for the ticket's lines (not modifiers or comments) */
    public function sopt(int $ticketId): array
    {
        $cfg = KdsSettings::get();
        $groups = DB::table('kds_dish_groups')->pluck('sdpt_sec', 'id')->all();
        $lines = OrderItem::where('ticket_id', $ticketId)->where('is_modifier', false)->where('is_comment', false)->get(['item_id', 'qty']);
        $items = DB::table('items')->whereIn('id', $lines->pluck('item_id')->filter()->unique())->get(['id', 'kds_group_id', 'sdpt_override_sec', 'recipe_cook_sec', 'recipe_cook_peak_sec', 'production_place_id'])->keyBy('id');
        $caps = DB::table('production_places')->pluck('capacity', 'id')->all();
        $level = app(Load::class)->current()['level'] ?? 'normal';
        $per = [];
        foreach ($lines as $l) {
            $it = $items[$l->item_id] ?? null;
            $st = (int) ($it->production_place_id ?? 0);
            $sd = $this->sdpt($it, $cfg, $groups, $level);
            $per[$st]['max'] = max($per[$st]['max'] ?? 0, $sd);
            $per[$st]['sum'] = ($per[$st]['sum'] ?? 0) + $sd * max(1, (int) ceil((float) $l->qty));
        }
        $t = [];
        foreach ($per as $st => $p) {
            $t[$st] = (int) round(max($p['max'], $p['sum'] / max(1, (int) ($caps[$st] ?? 2))));
        }

        return ['sopt_sec' => ($t ? max($t) : $cfg['skt_sec']) + $cfg['expo_buffer_sec'], 'stations' => $t];
    }

    /** Sets a standard and keeps the history: the old row is closed, a new one opened. */
    public function set(string $entity, int $id, ?int $sec, int $by): void
    {
        DB::transaction(function () use ($entity, $id, $sec, $by) {
            if ($entity === 'kitchen') {
                KdsSettings::put(['skt_sec' => $sec]);
            } elseif ($entity === 'group') {
                DB::table('kds_dish_groups')->where('id', $id)->update(['sdpt_sec' => $sec, 'updated_at' => now()]);
            } else {
                DB::table('items')->where('id', $id)->update(['sdpt_override_sec' => $sec]);
            }
            DB::table('kds_standard_versions')->where('entity', $entity)->where('entity_id', $id)->whereNull('valid_to')->update(['valid_to' => now()]);
            DB::table('kds_standard_versions')->insert(['entity' => $entity, 'entity_id' => $id, 'value_sec' => $sec, 'valid_from' => now(), 'changed_by' => $by]);
        });
    }
}

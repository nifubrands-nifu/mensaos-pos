<?php

namespace App\Services\Shelf;

use App\Exceptions\ApiException;
use App\Models\Catalog\Item;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Sync\SyncConfig;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Storage (shelf-life) control for dishes cooked ahead. Which dishes, how long they keep and the screen rules come from the
 * Back Office (shelf_item, shelf_setting). Dishes are cooked in batches, each with its own expiry. A sale takes from the oldest
 * batch first; selling an expired portion is recorded; deleting a sent item either writes it off (it is not added back) or puts it
 * back into its batch. The last cook or write-off can be corrected for a short window; a late correction is flagged as risky.
 */
class ShelfLife
{
    public const DEFAULTS = ['columns' => 4, 'writeoff_account' => '', 'show_stock_to_cashier' => false, 'edit_window_minutes' => 15, 'risky_after_minutes' => 5];

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        $rows = SyncConfig::active('shelf_setting');
        usort($rows, fn ($a, $b) => strcmp((string) ($a['code'] ?? ''), (string) ($b['code'] ?? '')));
        $d = $rows[0]['data'] ?? [];
        $out = self::DEFAULTS;
        foreach (self::DEFAULTS as $k => $def) {
            if (array_key_exists($k, $d) && $d[$k] !== null && $d[$k] !== '') {
                $out[$k] = is_bool($def) ? filter_var($d[$k], FILTER_VALIDATE_BOOLEAN) : (is_int($def) ? (int) $d[$k] : (string) $d[$k]);
            }
        }

        return $out;
    }

    /** The dishes under control, in screen order: item id => definition. @return array<int, array<string, mixed>> */
    public static function dishes(): array
    {
        $rows = SyncConfig::active('shelf_item');
        if (! $rows) {
            return [];
        }
        $items = Item::whereIn('sku', array_column($rows, 'code'))->get()->keyBy('sku');
        $out = [];
        foreach ($rows as $r) {
            $it = $items[$r['code']] ?? null;
            $mins = (int) ($r['data']['shelf_life_minutes'] ?? 0);
            if (! $it || $mins < 1) {
                continue;
            }
            $out[$it->id] = ['item_id' => $it->id, 'sku' => $r['code'], 'name' => $it->name, 'short' => ($r['data']['short_name'] ?? '') ?: $it->name, 'minutes' => $mins, 'position' => (int) ($r['data']['position'] ?? 999)];
        }
        uasort($out, fn ($a, $b) => [$a['position'], $a['name']] <=> [$b['position'], $b['name']]);

        return $out;
    }

    public static function tracked(int $itemId): ?array
    {
        return self::dishes()[$itemId] ?? null;
    }

    private function need(Staff $s, string $code): void
    {
        if (! $s->hasPermission($code)) {
            throw new ApiException("You don't have permission to do that ($code).", 'FORBIDDEN', 403, ['required' => [$code]]);
        }
    }

    private function dish(int $itemId): array
    {
        return self::tracked($itemId) ?? throw new ApiException('That dish is not under storage control.', 'NOT_TRACKED', 404);
    }

    private static function fmt(float $q): float
    {
        return round($q, 3);
    }

    // ------------------------------------------------------------------ the screen

    /** @return array<string, mixed> */
    public function board(?Staff $viewer = null): array
    {
        $rules = self::rules();
        $now = now();
        $batches = DB::table('shelf_batches')->where('remaining', '>', 0)->orderBy('expires_at')->get()->groupBy('item_id');
        $rows = [];
        foreach (self::dishes() as $id => $d) {
            $bs = $batches[$id] ?? collect();
            $fresh = $bs->filter(fn ($b) => Carbon::parse($b->expires_at)->gt($now));
            $expired = $bs->filter(fn ($b) => Carbon::parse($b->expires_at)->lte($now));
            $oldest = $bs->first();
            $last = DB::table('shelf_events')->where('item_id', $id)->whereIn('type', ['cook', 'writeoff', 'writeoff_all'])->orderByDesc('id')->first();
            $canEdit = $last && ! DB::table('shelf_events')->where('edits_event_id', $last->id)->exists() && Carbon::parse($last->created_at)->gt($now->copy()->subMinutes($rules['edit_window_minutes']));
            $rows[] = [
                'item_id' => $id, 'name' => $d['short'], 'full_name' => $d['name'], 'portions' => self::fmt((float) $fresh->sum('remaining')), 'expired' => self::fmt((float) $expired->sum('remaining')),
                'seconds_left' => $oldest ? (int) $now->diffInSeconds(Carbon::parse($oldest->expires_at), false) : null,
                'status' => $oldest ? (Carbon::parse($oldest->expires_at)->lte($now) ? 'expired' : 'fresh') : 'empty',
                'last' => $canEdit ? ['event_id' => $last->id, 'type' => $last->type, 'qty' => (float) $last->qty, 'at' => Carbon::parse($last->created_at)->toIso8601String()] : null,
            ];
        }

        return ['ok' => true, 'columns' => $rules['columns'], 'dishes' => $rows, 'edit_window_minutes' => $rules['edit_window_minutes'], 'server_time' => $now->toIso8601String()];
    }

    /** Unexpired portions per item, for the cashier's menu (only when the Back Office switched it on). @return array<int, float> */
    public static function portionsForCashier(): array
    {
        static $memo = [];
        $key = (int) DB::table('shelf_events')->max('id').'|'.now()->format('YmdHi').'|'.(SyncConfig::version() ?? 0);
        if (isset($memo[$key])) {
            return $memo[$key];
        }
        $memo = [$key => self::computePortions()];

        return $memo[$key];
    }

    /** @return array<int, float> */
    private static function computePortions(): array
    {
        if (! self::rules()['show_stock_to_cashier'] || ! self::dishes()) {
            return [];
        }
        $sum = DB::table('shelf_batches')->where('remaining', '>', 0)->where('expires_at', '>', now())->selectRaw('item_id, SUM(remaining) q')->groupBy('item_id')->pluck('q', 'item_id');
        $out = [];
        foreach (self::dishes() as $id => $_) {
            $out[$id] = self::fmt((float) ($sum[$id] ?? 0));
        }

        return $out;
    }

    // ------------------------------------------------------------------ cook and write off

    public function cook(Staff $by, int $itemId, float $qty): array
    {
        $this->need($by, 'SHELF_COOK');
        $d = $this->dish($itemId);
        $this->checkQty($qty);

        return DB::transaction(function () use ($by, $d, $qty) {
            $now = now();
            $bid = DB::table('shelf_batches')->insertGetId(['item_id' => $d['item_id'], 'qty' => $qty, 'remaining' => $qty, 'cooked_at' => $now, 'expires_at' => $now->copy()->addMinutes($d['minutes']), 'cook_staff_id' => $by->id, 'created_at' => $now, 'updated_at' => $now]);
            $eid = $this->event($d['item_id'], $bid, 'cook', $qty, $by);
            AuditLogger::log('shelf_cooked', null, ['item' => $d['name'], 'qty' => $qty], null, $by->id);

            return ['batch_id' => $bid, 'event_id' => $eid, 'expires_at' => $now->copy()->addMinutes($d['minutes'])->toIso8601String()];
        });
    }

    public function writeOff(Staff $by, int $itemId, float $qty, ?string $reason = null): array
    {
        $this->need($by, 'SHELF_WRITEOFF');
        $d = $this->dish($itemId);
        $this->checkQty($qty);

        return DB::transaction(function () use ($by, $d, $qty, $reason) {
            $takes = $this->takeOff($d, $qty);
            $eid = $this->event($d['item_id'], $takes[0]['batch_id'] ?? null, 'writeoff', $qty, $by, null, $reason, ['takes' => $takes, 'account' => self::rules()['writeoff_account']]);
            AuditLogger::log('shelf_written_off', null, ['item' => $d['name'], 'qty' => $qty, 'reason' => $reason], null, $by->id);

            return ['event_id' => $eid];
        });
    }

    public function writeOffAll(Staff $by, ?string $reason = null): int
    {
        $this->need($by, 'SHELF_WRITEOFF');
        $n = 0;

        return DB::transaction(function () use ($by, $reason, &$n) {
            foreach (self::dishes() as $id => $d) {
                $left = (float) DB::table('shelf_batches')->where('item_id', $id)->sum('remaining');
                if ($left > 0) {
                    $takes = $this->takeOff($d, $left);
                    $this->event($id, $takes[0]['batch_id'] ?? null, 'writeoff_all', $left, $by, null, $reason, ['takes' => $takes, 'account' => self::rules()['writeoff_account']]);
                    $n++;
                }
            }

            return $n;
        });
    }

    /** Takes from the oldest batch first (expired ones go first as they are the oldest). */
    private function takeOff(array $d, float $qty): array
    {
        $bs = DB::table('shelf_batches')->where('item_id', $d['item_id'])->where('remaining', '>', 0)->orderBy('expires_at')->lockForUpdate()->get();
        $have = (float) $bs->sum('remaining');
        if ($qty > $have + 0.0005) {
            throw new ApiException('Only '.self::fmt($have).' of '.$d['name'].' in stock. Enter the right number.', 'STOCK_EXCEEDED', 422, ['available' => self::fmt($have)]);
        }
        $left = $qty;
        $takes = [];
        foreach ($bs as $b) {
            if ($left <= 0.0005) {
                break;
            }
            $t = min($left, (float) $b->remaining);
            DB::table('shelf_batches')->where('id', $b->id)->update(['remaining' => round((float) $b->remaining - $t, 3), 'updated_at' => now()]);
            $takes[] = ['batch_id' => $b->id, 'qty' => round($t, 3)];
            $left -= $t;
        }

        return $takes;
    }

    /** Corrects the last cook or write-off of a dish, within the window. A correction long after the cook is flagged risky. */
    public function edit(Staff $by, int $eventId, float $newQty): void
    {
        if ($newQty < 0) {
            throw new ApiException('Enter the correct quantity.', 'BAD_VALUE', 422);
        }
        $rules = self::rules();
        DB::transaction(function () use ($by, $eventId, $newQty, $rules) {
            $e = DB::table('shelf_events')->lockForUpdate()->find($eventId) ?? throw new ApiException('That operation was not found.', 'NOT_FOUND', 404);
            $isCook = $e->type === 'cook';
            $this->need($by, $isCook ? 'SHELF_COOK' : 'SHELF_WRITEOFF');
            if (! in_array($e->type, ['cook', 'writeoff', 'writeoff_all'], true)) {
                throw new ApiException('Only a cook or a write-off can be corrected.', 'BAD_STATE', 409);
            }
            $last = DB::table('shelf_events')->where('item_id', $e->item_id)->whereIn('type', ['cook', 'writeoff', 'writeoff_all'])->orderByDesc('id')->value('id');
            if ((int) $last !== (int) $e->id || DB::table('shelf_events')->where('edits_event_id', $e->id)->exists()) {
                throw new ApiException('Only the last operation on this dish can be corrected, once.', 'NOT_LAST', 409);
            }
            $age = Carbon::parse($e->created_at)->diffInMinutes(now());
            if ($age > $rules['edit_window_minutes']) {
                throw new ApiException('It can only be corrected within '.$rules['edit_window_minutes'].' minutes.', 'EDIT_WINDOW_PASSED', 409);
            }
            $d = $this->dish((int) $e->item_id);
            $risky = $age > $rules['risky_after_minutes'];
            if ($isCook) {
                $b = DB::table('shelf_batches')->lockForUpdate()->find($e->batch_id);
                $used = (float) $b->qty - (float) $b->remaining;
                if ($newQty + 0.0005 < $used) {
                    throw new ApiException('Already '.self::fmt($used).' of that batch was sold or written off.', 'BAD_VALUE', 422);
                }
                DB::table('shelf_batches')->where('id', $b->id)->update(['qty' => $newQty, 'remaining' => round($newQty - $used, 3), 'updated_at' => now()]);
            } else {
                foreach ((array) (json_decode((string) $e->meta, true)['takes'] ?? []) as $t) {
                    DB::table('shelf_batches')->where('id', $t['batch_id'])->increment('remaining', $t['qty']);
                }
                $takes = $newQty > 0 ? $this->takeOff($d, $newQty) : [];
                DB::table('shelf_events')->where('id', $e->id)->update(['qty' => $newQty, 'meta' => json_encode(['takes' => $takes, 'account' => self::rules()['writeoff_account']])]);
            }
            $isCook && DB::table('shelf_events')->where('id', $e->id)->update(['qty' => $newQty]);
            $this->event($d['item_id'], $e->batch_id, 'edit', $newQty, $by, (int) $e->id, null, ['was' => (float) $e->qty, 'minutes_after' => $age, 'of' => $e->type], $risky);
            AuditLogger::log('shelf_corrected', null, ['item' => $d['name'], 'was' => (float) $e->qty, 'now' => $newQty, 'risky' => $risky], null, $by->id);
        });
    }

    // ------------------------------------------------------------------ sales and deletes (called by the order code)

    /** A sent line sells portions: the oldest batch runs down first. Selling an expired portion is recorded. */
    public function sold(OrderItem $line): void
    {
        if (! $line->item_id || ! ($d = self::tracked((int) $line->item_id)) || (float) $line->qty <= 0) {
            return;
        }
        if (DB::table('shelf_events')->where('order_item_id', $line->id)->whereIn('type', ['sold', 'sold_expired'])->exists()) {
            return;   // already counted (a retry)
        }
        DB::transaction(function () use ($line, $d) {
            $left = (float) $line->qty;
            $now = now();
            foreach (DB::table('shelf_batches')->where('item_id', $d['item_id'])->where('remaining', '>', 0)->orderBy('expires_at')->lockForUpdate()->get() as $b) {
                if ($left <= 0.0005) {
                    break;
                }
                $t = min($left, (float) $b->remaining);
                DB::table('shelf_batches')->where('id', $b->id)->update(['remaining' => round((float) $b->remaining - $t, 3), 'updated_at' => $now]);
                $exp = Carbon::parse($b->expires_at);
                $isExpired = $exp->lte($now);
                DB::table('shelf_events')->insert(['item_id' => $d['item_id'], 'batch_id' => $b->id, 'type' => $isExpired ? 'sold_expired' : 'sold', 'qty' => round($t, 3), 'staff_id' => $line->added_by_staff_id ?? null, 'order_item_id' => $line->id,
                    'meta' => json_encode(['cooked_at' => Carbon::parse($b->cooked_at)->toIso8601String(), 'expired_for_min' => $isExpired ? (int) $exp->diffInMinutes($now) : null]), 'created_at' => $now]);
                $left -= $t;
            }
        });
    }

    /** A sent line was deleted without a write-off: its portions go back into the batches they came from. */
    public function returned(OrderItem $line): void
    {
        $sold = DB::table('shelf_events')->where('order_item_id', $line->id)->whereIn('type', ['sold', 'sold_expired'])->get();
        if ($sold->isEmpty() || DB::table('shelf_events')->where('order_item_id', $line->id)->where('type', 'return')->exists()) {
            return;
        }
        DB::transaction(function () use ($sold, $line) {
            foreach ($sold as $e) {
                DB::table('shelf_batches')->where('id', $e->batch_id)->increment('remaining', (float) $e->qty);
                DB::table('shelf_events')->insert(['item_id' => $e->item_id, 'batch_id' => $e->batch_id, 'type' => 'return', 'qty' => $e->qty, 'order_item_id' => $line->id, 'created_at' => now()]);
            }
        });
    }

    // ------------------------------------------------------------------ report

    /** Cooking, write-offs and sales of expired dishes; and the risky corrections. @return array<string, mixed> */
    public function report(Staff $by, string $from, string $to): array
    {
        $this->need($by, 'SHELF_REPORT');
        $a = Carbon::parse($from)->startOfDay();
        $b = Carbon::parse($to)->endOfDay();
        if ($b->lt($a) || $a->diffInDays($b) > 92) {
            throw new ApiException('Choose a period of up to 92 days.', 'BAD_VALUE', 422);
        }
        $names = collect(self::dishes())->pluck('name', 'item_id');
        $staff = Staff::pluck('name', 'id');
        $ev = DB::table('shelf_events')->whereBetween('created_at', [$a, $b])->whereIn('type', ['cook', 'writeoff', 'writeoff_all', 'sold_expired'])->orderBy('created_at')->get();
        $rows = $ev->map(function ($e) use ($names, $staff) {
            $m = (array) json_decode((string) $e->meta, true);

            return ['id' => $e->id, 'at' => Carbon::parse($e->created_at)->toIso8601String(), 'type' => $e->type, 'dish' => $names[$e->item_id] ?? ('#'.$e->item_id), 'qty' => (float) $e->qty, 'by' => $staff[$e->staff_id] ?? null, 'risky' => (bool) $e->risky,
                'cooked_at' => $m['cooked_at'] ?? null, 'expired_for_min' => $m['expired_for_min'] ?? null, 'was' => $m['was'] ?? null];
        })->values();
        $risky = DB::table('shelf_events as ed')->join('shelf_events as o', 'o.id', '=', 'ed.edits_event_id')->where('ed.type', 'edit')->where('ed.risky', true)->whereBetween('ed.created_at', [$a, $b])
            ->get(['ed.item_id', 'ed.qty as new_qty', 'ed.meta as edit_meta', 'ed.created_at as edited_at', 'ed.staff_id as edited_by', 'o.created_at as op_at', 'o.staff_id as op_by', 'o.type as op_type'])
            ->map(function ($r) use ($names, $staff) {
                $old = (float) (((array) json_decode((string) $r->edit_meta, true))['was'] ?? 0);

                return ['dish' => $names[$r->item_id] ?? ('#'.$r->item_id), 'type' => $r->op_type, 'prepared_by' => $staff[$r->op_by] ?? null, 'prepared_at' => Carbon::parse($r->op_at)->toIso8601String(), 'old_qty' => $old,
                    'edited_by' => $staff[$r->edited_by] ?? null, 'edited_at' => Carbon::parse($r->edited_at)->toIso8601String(), 'new_qty' => (float) $r->new_qty, 'difference' => round((float) $r->new_qty - $old, 3)];
            })->values();

        return ['ok' => true, 'from' => $a->toDateString(), 'to' => $b->toDateString(), 'events' => $rows, 'risky' => $risky,
            'totals' => ['cooked' => (float) $rows->where('type', 'cook')->sum('qty'), 'written_off' => (float) $rows->whereIn('type', ['writeoff', 'writeoff_all'])->sum('qty'), 'sold_expired' => (float) $rows->where('type', 'sold_expired')->sum('qty')]];
    }

    // ------------------------------------------------------------------ plumbing

    private function checkQty(float $q): void
    {
        if ($q <= 0 || $q > 100000) {
            throw new ApiException('Enter how many dishes.', 'BAD_VALUE', 422);
        }
    }

    private function event(int $itemId, ?int $batchId, string $type, float $qty, ?Staff $by, ?int $edits = null, ?string $reason = null, array $meta = [], bool $risky = false): int
    {
        return DB::table('shelf_events')->insertGetId(['item_id' => $itemId, 'batch_id' => $batchId, 'type' => $type, 'qty' => $qty, 'staff_id' => $by?->id, 'edits_event_id' => $edits, 'risky' => $risky,
            'reason' => $reason ? mb_substr($reason, 0, 80) : null, 'meta' => $meta ? json_encode($meta) : null, 'created_at' => now()]);
    }
}

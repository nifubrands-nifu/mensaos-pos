<?php

namespace App\Services\Kds;

use App\Exceptions\ApiException;
use App\Models\Staff;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Semi-finished batches (guide section 8) and the inventory information side (section 9).
 * The only transaction a chef does on the KDS is producing a batch. Using, writing off, moving a batch and logging temperatures need KDS_INVENTORY.
 * Status: fresh, expiring (under expiring_pct of the shelf life left), expired (wastage is logged by itself), used.
 */
class Batches
{
    public function produce(Staff $by, int $prepItemId, float $qty, ?string $note = null): array
    {
        $item = DB::table('kds_prep_items')->where('is_active', true)->find($prepItemId) ?? throw new ApiException('Choose what you are making.', 'NOT_FOUND', 404);
        if ($qty <= 0 || $qty > 10000) {
            throw new ApiException('Enter the quantity made.', 'BAD_VALUE', 422);
        }

        return DB::transaction(function () use ($by, $item, $qty, $note) {
            $now = now();
            $n = DB::table('kds_batches')->whereDate('produced_at', $now->toDateString())->count() + 1;
            $no = 'B-'.$now->format('ymd').'-'.str_pad((string) $n, 3, '0', STR_PAD_LEFT);
            $id = DB::table('kds_batches')->insertGetId(['batch_no' => $no, 'prep_item_id' => $item->id, 'name' => $item->name, 'qty' => $qty, 'remaining' => $qty, 'unit' => $item->unit, 'produced_at' => $now,
                'shelf_life_sec' => $item->shelf_life_sec, 'expires_at' => $now->copy()->addSeconds($item->shelf_life_sec), 'chef_id' => $by->id, 'storage_id' => $item->storage_id, 'status' => 'fresh',
                'note' => $note ? mb_substr($note, 0, 200) : null, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('kds_batch_movements')->insert(['batch_id' => $id, 'type' => 'produced', 'qty' => $qty, 'staff_id' => $by->id, 'created_at' => $now]);
            // the raw ingredients leave stock as the batch is made (the POS stock record the sales also use)
            foreach ((array) json_decode((string) $item->inputs, true) as $in) {
                if (! empty($in['ingredient_id']) && ! empty($in['qty_per_unit']) && DB::table('ingredients')->where('id', $in['ingredient_id'])->exists()) {
                    DB::table('stock_movements')->insert(['ingredient_id' => (int) $in['ingredient_id'], 'qty' => -round($qty * (float) $in['qty_per_unit'], 4), 'reason' => 'batch', 'created_by_staff_id' => $by->id, 'created_at' => $now]);
                }
            }
            DB::table('kds_events')->insert(['type' => 'batch.created', 'staff_id' => $by->id, 'payload' => json_encode(['batch_no' => $no, 'item' => $item->name, 'qty' => $qty, 'expires_at' => $now->copy()->addSeconds($item->shelf_life_sec)->toIso8601String()]), 'created_at' => $now]);
            \App\Services\Sync\Journal::safely(fn () => \App\Services\Sync\Journal::record('kitchen.batch_produced', "kitchen.batch_produced:$id", $now, ['batch_no' => $no, 'item' => $item->name, 'external_code' => $item->external_code,
                'qty' => $qty, 'unit' => $item->unit, 'produced_at' => $now->toIso8601String(), 'expires_at' => $now->copy()->addSeconds($item->shelf_life_sec)->toIso8601String(), 'chef_code' => $by->external_code ?? null]));

            return ['id' => $id, 'batch_no' => $no, 'expires_at' => $now->copy()->addSeconds($item->shelf_life_sec)->toIso8601String()];
        });
    }

    /** Take some out of a batch (use) or write it off (waste). Needs KDS_INVENTORY (checked by the caller). */
    public function take(Staff $by, int $batchId, float $qty, string $type, ?string $reason): void
    {
        if (! in_array($type, ['used', 'wasted'], true) || $qty <= 0) {
            throw new ApiException('Enter the quantity.', 'BAD_VALUE', 422);
        }
        DB::transaction(function () use ($by, $batchId, $qty, $type, $reason) {
            $b = DB::table('kds_batches')->lockForUpdate()->find($batchId) ?? throw new ApiException('Batch not found.', 'NOT_FOUND', 404);
            if ($qty > (float) $b->remaining + 0.0005) {
                throw new ApiException('Only '.rtrim(rtrim(number_format((float) $b->remaining, 3, '.', ''), '0'), '.').' '.$b->unit.' left in that batch.', 'BAD_VALUE', 422);
            }
            $left = max(0, round((float) $b->remaining - $qty, 3));
            DB::table('kds_batches')->where('id', $b->id)->update(['remaining' => $left, 'status' => $left <= 0 ? ($type === 'wasted' ? 'expired' : 'used') : $b->status, 'updated_at' => now()]);
            DB::table('kds_batch_movements')->insert(['batch_id' => $b->id, 'type' => $type, 'qty' => $qty, 'reason' => $reason ? mb_substr($reason, 0, 60) : null, 'staff_id' => $by->id, 'created_at' => now()]);
        });
    }

    public function logTemperature(Staff $by, int $storageId, float $temp): array
    {
        $s = DB::table('kds_storages')->find($storageId) ?? throw new ApiException('Storage not found.', 'NOT_FOUND', 404);
        $ok = ($s->min_c === null || $temp >= (float) $s->min_c) && ($s->max_c === null || $temp <= (float) $s->max_c);
        DB::table('kds_temp_logs')->insert(['storage_id' => $s->id, 'temp_c' => $temp, 'in_range' => $ok, 'staff_id' => $by->id, 'logged_at' => now()]);
        $ok || DB::table('kds_events')->insert(['type' => 'alert_raised', 'staff_id' => $by->id, 'payload' => json_encode(['kind' => 'temperature', 'storage' => $s->name, 'temp_c' => $temp]), 'created_at' => now()]);

        return ['in_range' => $ok];
    }

    /** Moves statuses on with the clock and writes off what expired. Runs every few minutes. @return int batches that expired now */
    public function sweep(): int
    {
        $pct = (int) KdsSettings::get()['expiring_pct'];
        $now = now();
        $n = 0;
        foreach (DB::table('kds_batches')->whereIn('status', ['fresh', 'expiring'])->get() as $b) {
            $exp = Carbon::parse($b->expires_at);
            if ($exp->lte($now)) {
                if ((float) $b->remaining > 0) {
                    DB::table('kds_batch_movements')->insert(['batch_id' => $b->id, 'type' => 'wasted', 'qty' => $b->remaining, 'reason' => 'expired', 'created_at' => $now]);
                    DB::table('kds_events')->insert(['type' => 'batch.expired', 'payload' => json_encode(['batch_no' => $b->batch_no, 'item' => $b->name, 'qty' => (float) $b->remaining, 'unit' => $b->unit]), 'created_at' => $now]);
                }
                DB::table('kds_batches')->where('id', $b->id)->update(['status' => 'expired', 'remaining' => 0, 'updated_at' => $now]);
                $n++;
            } elseif ($b->status === 'fresh' && $now->diffInSeconds($exp) < $b->shelf_life_sec * $pct / 100) {
                DB::table('kds_batches')->where('id', $b->id)->update(['status' => 'expiring', 'updated_at' => $now]);
            }
        }

        return $n;
    }
}

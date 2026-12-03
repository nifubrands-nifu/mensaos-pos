<?php

namespace App\Services\Kitchen;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\PrintJob;
use App\Services\Devices\PrintService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where an item is made decides where its ticket goes: one kitchen ticket per production place, printed on that place's printer(s)
 * and shown on that place's kitchen-display station. Items with no production place keep the old behaviour (the default kitchen printer,
 * and every station that has no place filter).
 */
class ProductionRouting
{
    /** @param iterable<int|null> $itemIds @return array<int, int|null> item id => production place id */
    public static function placeMap(iterable $itemIds): array
    {
        $ids = collect($itemIds)->filter()->unique()->values();

        return $ids->isEmpty() ? [] : Item::whereIn('id', $ids)->pluck('production_place_id', 'id')->all();
    }

    /** @return array<int, array{id: int, name: string, code: string}> */
    public static function names(): array
    {
        return DB::table('production_places')->get(['id', 'name', 'code'])->mapWithKeys(fn ($p) => [(int) $p->id => ['id' => (int) $p->id, 'name' => (string) $p->name, 'code' => (string) $p->code]])->all();
    }

    /**
     * Groups order lines by production place. The key is the place id, or 0 for "no place".
     *
     * @param  Collection<int, \App\Models\OrderItem>  $lines
     * @return array<int, Collection<int, \App\Models\OrderItem>>
     */
    public static function group(Collection $lines): array
    {
        $map = self::placeMap($lines->pluck('item_id'));
        $out = [];
        foreach ($lines as $l) {
            $out[(int) ($map[$l->item_id] ?? 0)][] = $l;
        }

        return array_map(fn ($g) => collect($g), $out);
    }

    /**
     * One kitchen-cancel ticket per production place for the given lines.
     *
     * @param  Collection<int, \App\Models\OrderItem>  $lines
     * @param  array<string, mixed>  $payload  shared payload (order_id, cancel, label, reason, voided…); 'lines' is filled in per place
     * @return list<PrintJob>
     */
    public static function cancelTickets(Order $order, Collection $lines, array $payload, ?int $staffId): array
    {
        $names = self::names();
        $jobs = [];
        foreach (self::group($lines) as $placeId => $group) {
            $job = PrintJob::create(['order_id' => $order->id, 'kind' => 'kitchen_cancel', 'status' => 'pending', 'created_by_staff_id' => $staffId, 'payload' => $payload + [
                'place_id' => $placeId ?: null, 'place' => $placeId ? ($names[$placeId]['name'] ?? null) : null,
                'lines' => $group->map(fn ($l) => ['qty' => (float) $l->qty, 'name' => $l->name, 'guest' => $l->guest_number, 'course_no' => $l->course_no])->values()->all(),
            ]]);
            app(PrintService::class)->attemptAfterCommit($job->id);
            $jobs[] = $job;
        }

        return $jobs;
    }
}

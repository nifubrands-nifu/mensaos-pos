<?php

namespace App\Services\Delivery;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;

/** The kitchen workload grid: time slots down the side, delivery and pickup orders due in each slot, and the items per preparation station. */
final class Workload
{
    /** @return array{interval: int, stations: list<array{id: ?int, name: string}>, slots: list<array<string, mixed>>} */
    public static function grid(?Carbon $from = null, int $slots = 12): array
    {
        $interval = max(5, (int) DeliverySettings::get()['workload_minutes']);
        $from = ($from ?? now())->copy()->second(0);
        $from->minute((int) (floor($from->minute / $interval) * $interval));
        $to = $from->copy()->addMinutes($interval * $slots);
        $orders = Order::where(fn ($q) => $q->where('fulfilment', 'delivery')->orWhere('order_type', 'take_out'))->whereNotNull('promised_at')->whereBetween('promised_at', [$from, $to])
            ->where('status', '!=', 'voided')->where(fn ($q) => $q->whereNull('delivery_state')->orWhereNotIn('delivery_state', ['closed', 'cancelled', 'out', 'delivered']))->whereNull('delivered_at')->whereNull('collected_at')->get();
        $items = OrderItem::whereIn('order_id', $orders->pluck('id'))->where('is_modifier', false)->where('is_comment', false)->get()->groupBy('order_id');
        $placeOf = \App\Models\Catalog\Item::whereIn('id', $items->flatten()->pluck('item_id')->unique())->pluck('production_place_id', 'id');
        $places = \Illuminate\Support\Facades\DB::table('production_places')->pluck('name', 'id')->all();
        $stations = collect($places)->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values()->all() ?: [['id' => null, 'name' => 'Kitchen']];

        $rows = [];
        for ($i = 0; $i < $slots; $i++) {
            $start = $from->copy()->addMinutes($i * $interval);
            $end = $start->copy()->addMinutes($interval);
            $in = $orders->filter(fn ($o) => $o->promised_at->gte($start) && $o->promised_at->lt($end));
            $byStation = [];
            foreach ($in as $o) {
                foreach ($items[$o->id] ?? [] as $l) {
                    $sid = $placeOf[$l->item_id] ?? null;
                    $key = isset($places[$sid]) ? (int) $sid : ($stations[0]['id'] ?? null);
                    $byStation[(string) $key] = ($byStation[(string) $key] ?? 0) + max(1, (int) round((float) $l->qty));
                }
            }
            $rows[] = ['time' => $start->format('H:i'), 'at' => $start->toIso8601String(), 'orders' => $in->count(), 'delivery' => $in->where('fulfilment', 'delivery')->count(), 'pickup' => $in->where('fulfilment', '!=', 'delivery')->count(), 'stations' => $byStation];
        }

        return ['interval' => $interval, 'stations' => $stations, 'slots' => $rows];
    }
}

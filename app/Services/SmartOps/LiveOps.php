<?php

namespace App\Services\SmartOps;

use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Models\Staff;
use App\Services\Orders\TotalsService;
use Illuminate\Support\Facades\DB;

/**
 * Smart Ops: what is happening on the floor right now, as one small JSON snapshot for the Back Office (and so the Owner app).
 * Read-only. Built from the live orders; it never changes anything, and a failure here must never stop a till sync.
 */
final class LiveOps
{
    /** Audit events the owner should see, with what to call them and how serious they are. */
    public const SENSITIVE = [
        'order_voided' => ['void', 'high', 'Order voided'],
        'item_deleted_post_print' => ['void_item', 'high', 'Item removed after it was sent'],
        'guest_bill_voided' => ['void_bill', 'medium', 'Bill voided'],
        'document_reprinted' => ['reprint', 'high', 'Receipt reprinted'],
        'refund_issued' => ['refund', 'high', 'Refund'],
        'cash_no_sale' => ['no_sale', 'high', 'Drawer opened with no sale'],
        'device_drawer_opened' => ['no_sale', 'medium', 'Drawer opened'],
        'till_shortage_charged' => ['till_shortage', 'high', 'Till shortage'],
        'order_closed_unpaid' => ['closed_unpaid', 'high', 'Closed without payment'],
        'discount_applied' => ['discount', 'medium', 'Discount applied'],
        'discount_removed' => ['discount', 'low', 'Discount removed'],
        'order_transferred' => ['transfer', 'medium', 'Order transferred to another waiter'],
        'orders_merged' => ['merge', 'low', 'Orders merged'],
        'price_list_changed_off_schedule' => ['price_change', 'medium', 'Price list changed off schedule'],
        'weight_adjusted_post_cook' => ['weight_change', 'medium', 'Weight changed after cooking'],
        'service_charge_changed' => ['service_charge', 'medium', 'Service charge changed'],
        'permission_denied' => ['denied', 'low', 'Action refused for lack of rights'],
    ];

    private static function cents(mixed $v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /** @return array<string, mixed> */
    public static function snapshot(): array
    {
        $totals = app(TotalsService::class);
        $orders = Order::whereIn('status', Order::LIVE)->with(['items', 'discounts'])->orderBy('opened_at')->get();
        $tableIds = DB::table('order_tables')->whereIn('order_id', $orders->pluck('id'))->get()->groupBy('order_id');
        $labels = RestaurantTable::pluck('label', 'id');
        $staff = Staff::whereIn('id', $orders->pluck('waiter_id')->unique())->pluck('name', 'id');

        $rows = $orders->map(function (Order $o) use ($totals, $tableIds, $labels, $staff) {
            $ids = ($tableIds[$o->id] ?? collect())->pluck('table_id')->all() ?: array_filter([$o->table_id]);
            $t = $totals->forOrder($o);

            return ['id' => $o->id, 'number' => $o->external_number, 'kind' => $o->order_type_code ?: $o->order_type, 'tables' => array_values(array_map(fn ($i) => $labels[$i] ?? '?', $ids)), 'table_ids' => array_values($ids),
                'place' => $o->tab_name ?: implode(' + ', array_map(fn ($i) => $labels[$i] ?? '?', $ids)) ?: ucfirst(str_replace('_', ' ', (string) $o->order_type)),
                'waiter' => $staff[$o->waiter_id] ?? '', 'waiter_id' => $o->waiter_id, 'guests' => (int) $o->guest_count, 'status' => $o->status, 'held' => (bool) $o->held_at,
                'items' => (int) ($t['item_count'] ?? 0), 'total_cents' => self::cents($t['total'] ?? 0), 'opened_at' => $o->opened_at?->toIso8601String(), 'minutes_open' => (int) $o->opened_at?->diffInMinutes(now()),
                'bill_printed' => $o->status === 'guest_bill_printed' || $o->status === 'printed', 'priority' => (bool) $o->top_priority];
        })->values();
        $byTable = [];
        foreach ($rows as $r) {
            foreach ($r['table_ids'] as $tid) {
                $byTable[$tid] = $r;
            }
        }

        $sections = Section::orderBy('sort_order')->get()->map(function (Section $s) use ($byTable) {
            $tables = RestaurantTable::where('section_id', $s->id)->orderBy('label')->get()->map(function (RestaurantTable $t) use ($byTable) {
                $o = $byTable[$t->id] ?? null;

                return ['label' => $t->label, 'seats' => (int) $t->seats, 'status' => $o ? ($o['bill_printed'] ? 'bill' : 'occupied') : 'free', 'order_id' => $o['id'] ?? null, 'guests' => $o['guests'] ?? 0,
                    'waiter' => $o['waiter'] ?? null, 'total_cents' => $o['total_cents'] ?? 0, 'minutes_open' => $o['minutes_open'] ?? null];
            })->values();

            return ['name' => $s->name, 'tables' => $tables, 'occupied' => $tables->where('status', '!=', 'free')->count(), 'total' => $tables->count()];
        })->values();

        $waiters = $rows->groupBy('waiter_id')->map(fn ($g) => ['name' => $g->first()['waiter'], 'open_orders' => $g->count(), 'guests' => $g->sum('guests'), 'open_value_cents' => $g->sum('total_cents'),
            'oldest_minutes' => $g->max('minutes_open')])->sortByDesc('open_value_cents')->values();

        $tablesAll = $sections->sum('total');
        $occ = $sections->sum('occupied');
        $today = now()->startOfDay();
        $sales = Order::where('status', 'closed')->where('closed_at', '>=', $today);
        $voids = DB::table('audit_log')->where('created_at', '>=', $today)->whereIn('event_type', ['order_voided', 'item_deleted_post_print', 'guest_bill_voided'])->count();
        $sens = DB::table('audit_log')->where('created_at', '>=', $today)->whereIn('event_type', array_keys(self::SENSITIVE))->where('event_type', '!=', 'permission_denied')->count();
        $clocked = \App\Models\AttendanceSession::whereNull('clock_out_at')->whereNull('voided_at')->count();

        return ['terminal' => (string) config('pos.sync.terminal'), 'at' => now()->toIso8601String(),
            'kpis' => ['open_bills' => $rows->count(), 'open_value_cents' => $rows->sum('total_cents'), 'guests' => $rows->sum('guests'), 'tables_total' => $tablesAll, 'tables_occupied' => $occ,
                'occupancy_pct' => $tablesAll ? round($occ / $tablesAll * 100, 1) : 0, 'waiters_active' => $waiters->count(), 'staff_clocked_in' => $clocked, 'orders_today' => (clone $sales)->count(),
                'voids_today' => $voids, 'sensitive_today' => $sens, 'bills_waiting_payment' => $rows->where('bill_printed', true)->count()],
            'sections' => $sections, 'orders' => $rows->take(120)->values(), 'waiters' => $waiters];
    }

    /** One sensitive audit row as a journal payload. @return array<string, mixed>|null */
    public static function sensitiveEvent(\App\Models\AuditLog $a): ?array
    {
        $def = self::SENSITIVE[$a->event_type] ?? null;
        if (! $def) {
            return null;
        }
        $p = (array) ($a->payload ?? []);
        $order = $a->order_id ? Order::find($a->order_id) : null;
        $amount = null;
        foreach (['amount', 'total', 'value'] as $k) {
            if (isset($p[$k]) && is_numeric($p[$k])) {
                $amount = self::cents($p[$k]);
                break;
            }
        }
        $place = null;
        if ($order) {
            $place = $order->tab_name ?: RestaurantTable::find($order->table_id)?->label;
        }

        return ['audit_id' => $a->id, 'event' => $a->event_type, 'kind' => $def[0], 'severity' => $def[1], 'title' => $def[2], 'order_id' => $a->order_id, 'place' => $place,
            'waiter' => $order ? Staff::find($order->waiter_id)?->name : null, 'actor' => $a->actor_staff_id ? Staff::find($a->actor_staff_id)?->name : null,
            'authorised_by' => $a->authorizing_staff_id ? Staff::find($a->authorizing_staff_id)?->name : null, 'reason' => $a->reason, 'amount_cents' => $amount,
            'detail' => mb_substr(json_encode(array_diff_key($p, array_flip(['bills', 'guests']))), 0, 400), 'at' => ($a->created_at ?? now())->toIso8601String()];
    }
}

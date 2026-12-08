<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GuestBill;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Services\OpenOrders;
use Illuminate\Http\JsonResponse;

class TableController extends Controller
{
    /** Sections + tables + each table's live order status. */
    public function floorplan(): JsonResponse
    {
        $allowed = \App\Services\Service\TableAssignments::allowedTableIds(request()->user());   // null = sees everything
        $live = OpenOrders::fetch(['order_type' => 'table', 'include_held' => true])->keyBy('id');   // a held order still occupies its table
        // Every table an order holds (a grouped order holds several) shows that order; a split-off order sharing a table does not claim it.
        $orderByTable = \Illuminate\Support\Facades\DB::table('order_tables')->whereNotNull('active_key')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->table_id => $live->get($r->order_id)])->filter();
        $tablesBySection = RestaurantTable::all()->groupBy('section_id');
        $tones = \App\Services\OrderTones::for($live->keys()->all());

        $sections = Section::orderBy('sort_order')->get()->map(function (Section $section) use ($tablesBySection, $orderByTable, $tones, $allowed) {
            return [
                'id' => $section->id,
                'name' => $section->name,
                'tables' => ($tablesBySection[$section->id] ?? collect())->filter(fn (RestaurantTable $t) => $allowed === null || in_array((int) $t->id, $allowed, true))->map(function (RestaurantTable $table) use ($orderByTable, $tones) {
                    $order = $orderByTable[$table->id] ?? null;

                    return [
                        'id' => $table->id,
                        'label' => $table->label,
                        'shape' => $table->shape,
                        'x' => (float) $table->pos_x,
                        'y' => (float) $table->pos_y,
                        'seats' => $table->seats,
                        'status' => $order ? $order['status'] : 'available',
                        'tone' => $order ? ($tones[$order['id']] ?? null) : null,
                        'order' => $order ? [
                            'id' => $order['id'],
                            'waiter' => $order['waiter_name'],
                            'guest_count' => $order['guest_count'],
                            'minutes_open' => $order['minutes_open'],
                            'item_count' => count(array_filter($order['items'], fn ($i) => ! $i['is_modifier'])),
                            'subtotal' => round($order['subtotal'], 2),
                            'top_priority' => (bool) ($order['top_priority'] ?? false),
                            'issues' => $order['issues'] ?? [],
                            'courses' => array_values(array_unique(array_filter(array_column(array_filter($order['items'], fn ($i) => ! $i['is_modifier']), 'course')))),
                        ] : null,
                    ];
                })->values(),
            ];
        })->values();

        if ($allowed !== null) {
            $sections = $sections->filter(fn ($s) => $s['tables']->isNotEmpty())->values();   // a waiter sees only the sections that hold their tables
        }

        return response()->json(['ok' => true, 'restricted' => $allowed !== null, 'nothing_assigned' => $allowed !== null && $allowed === [], 'sections' => $sections, 'service' => \App\Services\Orders\ServiceRules::get()]);
    }

    /** Waiters with a one-line summary of each table they're serving. */
    public function allTables(): JsonResponse
    {
        $open = OpenOrders::fetch(['order_type' => 'table', 'include_held' => true]);
        $byWaiter = $open->groupBy('waiter_id');
        $tones = \App\Services\OrderTones::for($open->pluck('id')->all());

        $figure = $this->figureFor();
        $waiters = OpenOrders::waitersFor('table')->map(fn ($w) => [
            'id' => $w->id,
            'name' => $w->name,
            'sales_figure' => $figure($w->id),
            'orders' => ($byWaiter[$w->id] ?? collect())->map(fn ($o) => [
                'order_id' => $o['id'],
                'table_id' => $o['table_id'],
                'table_label' => $o['table_label'],
                'status' => $o['status'],
                'tone' => $tones[$o['id']] ?? null,          // gold = bill printed, green = everything served
                'minutes_open' => $o['minutes_open'],
                'guest_count' => $o['guest_count'],
                'item_count' => count(array_filter($o['items'], fn ($i) => ! $i['is_modifier'] && empty($i['is_comment']))),
                'issues' => $o['issues'],
                'subtotal' => round($o['subtotal'], 2),
                'total' => round($o['total'], 2),
            ])->values(),
        ])->values();

        $count = fn (string $st) => $open->where('status', $st)->count();

        return response()->json(['ok' => true, 'waiters' => $waiters, 'summary' => [
            'tables' => $open->count(), 'urgent' => $count('urgent'), 'flagged' => $count('flagged'), 'idle' => $count('idle'),
            'billed' => collect($tones)->filter(fn ($t) => $t === 'gold')->count(), 'served' => collect($tones)->filter(fn ($t) => $t === 'green')->count(),
            'total' => round($open->sum('total'), 2),
        ], 'currency_symbol' => (string) config('pos.currency_symbol', '')]);
    }

    /** Same waiter list as All Tables, with full order/item detail. */
    public function byWaiter(): JsonResponse
    {
        $all = OpenOrders::fetch(['order_type' => 'table', 'include_held' => true]);
        $tones = \App\Services\OrderTones::for($all->pluck('id')->all());
        $byWaiter = $all->groupBy('waiter_id');

        $figure = $this->figureFor();
        $waiters = OpenOrders::waitersFor('table')->map(fn ($w) => [
            'id' => $w->id,
            'name' => $w->name,
            'sales_figure' => $figure($w->id),
            'orders' => ($byWaiter[$w->id] ?? collect())->map(fn ($o) => ['table_label' => $o['table_label']] + OpenOrders::card($o, $tones))->values(),
        ])->values();

        return response()->json(['ok' => true, 'waiters' => $waiters]);
    }

    /** The personal sales figure is for F_VPSD holders only; everyone else gets null and the screens hide it. */
    private function figureFor(): \Closure
    {
        $may = auth()->user()?->hasPermission('F_VPSD') ?? false;
        $svc = app(\App\Services\Service\SalesFigure::class);

        return fn (int $id) => $may ? $svc->today($id) : null;
    }
}

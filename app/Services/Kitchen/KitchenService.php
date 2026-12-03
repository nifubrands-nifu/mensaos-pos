<?php

namespace App\Services\Kitchen;

use App\Exceptions\ApiException;
use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PrintJob;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Orders\AdjustmentService;
use App\Services\Orders\Authorization;
use App\Services\Orders\ItemEntry;
use App\Services\Orders\OrderService;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * What the kitchen sees. A ticket is the print job that sent a batch of lines; lines move queued -> cooking -> served.
 * Everything here reads or writes the same order_items rows the order screen uses, so the floor plan and the order
 * screen show the kitchen's progress without a second source of truth.
 */
class KitchenService
{
    private const FLOW = ['queued', 'cooking', 'ready', 'served'];

    public function __construct(private readonly Authorization $auth) {}

    /** Lines sent before tickets existed (or seeded directly) get a ticket of their own, one per order. */
    private function adoptOrphans(): void
    {
        $orphans = OrderItem::whereNull('ticket_id')->whereIn('status', ['queued', 'cooking'])->where('is_modifier', false)->get()->groupBy('order_id');
        foreach ($orphans as $orderId => $lines) {
            $job = PrintJob::create(['order_id' => $orderId, 'kind' => 'kitchen', 'status' => 'pending', 'payload' => ['legacy' => true, 'lines' => []]]);
            $job->forceFill(['created_at' => $lines->min('sent_at') ?? now()])->saveQuietly();
            $ids = $lines->pluck('id');
            OrderItem::where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('parent_id', $ids))->update(['ticket_id' => $job->id]);
        }
    }

    /** A station's place: a production place code (or id) from the screen's address, 'none' for items with no place, null for everything. */
    public static function placeFilter(?string $place): ?int
    {
        $place = trim((string) $place);
        if ($place === '') {
            return null;
        }
        if ($place === 'none') {
            return 0;
        }
        $row = \App\Models\Catalog\ProductionPlace::where('code', $place)->orWhere('id', ctype_digit($place) ? (int) $place : 0)->first();

        return $row ? (int) $row->id : -1;   // an unknown place shows nothing rather than everything
    }

    private static function placeOf(array|PrintJob $x): int
    {
        return (int) (((array) ($x instanceof PrintJob ? $x->payload : $x))['place_id'] ?? 0);
    }

    /** @return array<string, mixed> */
    public function board(?int $place = null): array
    {
        $this->adoptOrphans();
        $this->autoServe();
        $now = now();
        $recallCutoff = $now->copy()->subMinutes((int) config('pos.kitchen.recall_minutes', 60));

        $jobs = PrintJob::where('kind', 'kitchen')->whereNull('bumped_at')->orderBy('id')->get();
        $recalled = PrintJob::where('kind', 'kitchen')->where('bumped_at', '>=', $recallCutoff)->orderByDesc('bumped_at')->limit(20)->get();
        $cancels = PrintJob::where('kind', 'kitchen_cancel')->whereNull('bumped_at')->orderBy('id')->get();

        $everything = $this->tickets($jobs->merge($recalled));
        // Every ticket of an order knows its sister tickets at the other production places, so a station sees what else the order is waiting for.
        $byOrder = collect($everything)->groupBy('order_id');
        $everything = array_map(function (array $t) use ($byOrder) {
            $t['adjacent'] = $byOrder->get($t['order_id'], collect())->where('id', '!=', $t['id'])->map(fn (array $o) => [
                'id' => $o['id'], 'place_id' => $o['place_id'], 'place' => $o['place'] ?: 'Kitchen', 'bumped' => $o['bumped'], 'open_count' => $o['open_count'], 'ready_count' => $o['ready_count'], 'item_count' => count($o['items']),
                'state' => $o['bumped'] || $o['open_count'] === 0 ? 'ready' : (collect($o['items'])->contains('status', 'cooking') ? 'preparing' : 'waiting'),
            ])->values()->all();

            return $t;
        }, $everything);
        $tickets = $place === null ? $everything : array_values(array_filter($everything, fn (array $t) => (int) $t['place_id'] === $place));
        if ($place !== null) {
            $cancels = $cancels->filter(fn (PrintJob $j) => self::placeOf($j) === $place)->values();
        }
        // The kitchen board holds tickets with lines still to prepare; once every line is ready it moves to the dispatch screen.
        $active = array_values(array_filter($tickets, fn ($t) => ! $t['bumped'] && $t['open_count'] > 0));
        $done = array_values(array_filter($tickets, fn ($t) => $t['bumped'] || $t['open_count'] === 0));
        $dispatch = array_values(array_filter($tickets, fn ($t) => $t['ready_count'] > 0));

        $totals = [];
        foreach ($active as $t) {
            foreach ($t['items'] as $i) {
                if (! in_array($i['status'], ['ready', 'served'], true)) {
                    $totals[$i['name']] = ($totals[$i['name']] ?? 0) + $i['qty'];
                }
            }
        }
        arsort($totals);

        return [
            'server_time' => $now->toIso8601String(),
            'target_minutes' => (int) config('pos.kitchen.target_minutes', 12),
            'settings' => KitchenSettings::get(),
            'kds' => ['settings' => \App\Services\Kds\KdsSettings::get(), 'load' => app(\App\Services\Kds\Load::class)->tick(), 'shift' => app(\App\Services\Kds\Shifts::class)->summary()],
            'chefs' => $this->chefs(),
            'tickets' => $active,
            'dispatch' => $dispatch,
            'recalled' => array_slice(array_values(array_filter($done, fn ($t) => $t['bumped'])), 0, 20),
            'cancels' => $cancels->map(fn (PrintJob $j) => [
                'id' => $j->id, 'order_id' => $j->order_id, 'label' => $j->payload['label'] ?? 'Order '.$j->order_id,
                'lines' => $j->payload['lines'] ?? [], 'created_at' => $j->created_at?->toIso8601String(),
            ])->values()->all(),
            'items' => collect($totals)->map(fn ($q, $n) => ['name' => $n, 'qty' => $q])->values()->all(),
            'held' => $this->held($place),
            'places' => $this->stations($everything),
            'place' => $place,
            'hourly' => $this->hourly(),
        ];
    }

    /** The stations to offer on the kitchen display: every active production place set up as a station, with its open tickets. @return list<array<string, mixed>> */
    private function stations(array $tickets): array
    {
        return \App\Models\Catalog\ProductionPlace::where('is_active', true)->where('kds_station', true)->orderBy('name')->get()->map(fn ($p) => [
            'id' => (int) $p->id, 'code' => $p->code, 'name' => $p->name,
            'open' => count(array_filter($tickets, fn ($t) => (int) $t['place_id'] === (int) $p->id && ! $t['bumped'] && $t['open_count'] > 0)),
        ])->values()->all();
    }

    /** @param \Illuminate\Support\Collection<int, PrintJob> $jobs @return list<array<string, mixed>> */
    private function tickets($jobs): array
    {
        if ($jobs->isEmpty()) {
            return [];
        }
        $ids = $jobs->pluck('id');
        $lines = OrderItem::whereIn('ticket_id', $ids)->orderBy('id')->get();
        $mods = $lines->where('is_modifier', true)->groupBy('parent_id');
        $notesOf = $lines->where('is_comment', true)->whereNotNull('parent_id')->groupBy('parent_id');
        $orders = Order::with(['table:id,label', 'waiter:id,name'])->whereIn('id', $jobs->pluck('order_id')->unique())->get()->keyBy('id');
        $adjustable = Item::whereIn('id', $lines->pluck('item_id')->filter()->unique())->where('adjust_weight_after_cook', true)->pluck('id')->flip();
        $chefNames = \App\Models\Staff::whereIn('id', $lines->pluck('chef_id')->filter()->unique())->pluck('name', 'id');
        $seq = [];
        $target = (int) config('pos.kitchen.target_minutes', 12);
        $out = [];
        $placeNames = \App\Services\Kitchen\ProductionRouting::names();

        foreach ($jobs->sortBy('id') as $job) {
            $order = $orders[$job->order_id] ?? null;
            if (! $order || ! $order->isLive()) {
                continue;
            }
            $seq[$job->order_id] = ($seq[$job->order_id] ?? PrintJob::where('order_id', $job->order_id)->where('kind', 'kitchen')->where('id', '<', $job->id)->count()) + 1;
            $useCourses = ItemEntry::coursesEnabled($order);
            $mine = $lines->where('ticket_id', $job->id)->where('is_modifier', false)->where('is_comment', false);
            $items = $mine->map(fn (OrderItem $l) => [
                'id' => $l->id, 'qty' => (float) $l->qty, 'name' => $l->name, 'size' => $l->size_name, 'guest' => $l->guest_number, 'status' => $l->status,
                'course_no' => $l->course_no, 'course_name' => $useCourses ? ItemEntry::courseName($l->course_no) : null,
                'modifiers' => ($mods->get($l->id) ?? collect())->map(fn (OrderItem $m) => $m->ingredient_id && ! $m->option_id ? $m->qty.' × '.$m->name : ItemEntry::label($m))->values()->all(),
                'weighed' => $l->entry_source !== null, 'can_adjust_weight' => isset($adjustable[$l->item_id]), 'item_id' => $l->item_id,
                'cooking_at' => $l->cooking_at?->toIso8601String(), 'ready_at' => $l->ready_at?->toIso8601String(),
                'chef_id' => $l->chef_id, 'chef' => $l->chef_id ? ($chefNames[$l->chef_id] ?? null) : null,
                'notes' => ($notesOf->get($l->id) ?? collect())->pluck('name')->values()->all(),
            ])->values()->all();
            // Only notes that belong to no item (older orders) stay on the ticket as a whole.
            $comments = $lines->where('ticket_id', $job->id)->where('is_comment', true)->whereNull('parent_id')->pluck('name')->values()->all();
            $firedAt = $job->created_at;
            $targetSec = ($order->top_priority ? intdiv($target, 2) : $target) * 60;

            $upcoming = $useCourses
                ? OrderItem::where('order_id', $order->id)->where('status', OrderItem::NEW)->where('is_modifier', false)->where('is_comment', false)->get()
                    ->groupBy('course_no')->map(fn ($g, $n) => ['course_no' => (int) $n, 'course_name' => ItemEntry::courseName((int) $n), 'count' => $g->count()])->values()->all()
                : [];

            $out[] = [
                ...app(\App\Services\Kds\KdsTickets::class)->overlay($job),
                'id' => $job->id, 'ticket_no' => $order->id.'-'.$seq[$job->order_id], 'order_id' => $order->id,
                'place_id' => self::placeOf($job), 'place' => self::placeOf($job) ? ($placeNames[self::placeOf($job)]['name'] ?? null) : null,
                'table' => $order->table?->label, 'label' => $order->table?->label ? 'Table '.$order->table->label : ($order->tab_name ?: 'Quick receipt'),
                'guests' => (int) $order->guest_count, 'waiter' => $order->waiter?->name, 'vip' => (bool) $order->top_priority,
                'fired_at' => $firedAt?->toIso8601String(), 'elapsed_seconds' => $firedAt ? max(0, (int) $firedAt->diffInSeconds(now())) : 0,
                'target_seconds' => $targetSec, 'bumped' => $job->bumped_at !== null,
                'items' => $items, 'notes' => $comments, 'upcoming' => $upcoming,
                'open_count' => count(array_filter($items, fn ($i) => ! in_array($i['status'], ['ready', 'served'], true))),
                'ready_count' => count(array_filter($items, fn ($i) => $i['status'] === 'ready')),
                'delco' => $order->order_type === 'take_out' || $order->fulfilment === 'delivery' ? ($order->fulfilment === 'delivery' ? 'delivery' : 'collection') : null,
                'delco_step' => in_array($order->order_type, ['take_out', 'quick_service'], true) || $order->fulfilment === 'delivery' ? app(DelcoSteps::class)->next($order) : null,
            ];
        }

        return $out;
    }

    /**
     * Courses a waiter has taken but not fired yet, per order. The kitchen can release one from here.
     *
     * @return list<array<string, mixed>>
     */
    private function held(?int $place = null): array
    {
        $rows = OrderItem::where('status', OrderItem::NEW)->where('is_modifier', false)->where('is_comment', false)->where('course_no', '>', 1)->get(['order_id', 'course_no', 'item_id', 'guest_number']);
        if ($place !== null) {   // a station only offers to fire courses that hold something it makes
            $map = \App\Services\Kitchen\ProductionRouting::placeMap($rows->pluck('item_id'));
            $rows = $rows->filter(fn ($r) => (int) ($map[$r->item_id] ?? 0) === $place)->values();
        }
        if ($rows->isEmpty()) {
            return [];
        }
        $orders = Order::with(['table:id,label', 'waiter:id,name'])->whereIn('id', $rows->pluck('order_id')->unique())->get()->keyBy('id');
        $out = [];
        foreach ($rows->groupBy('order_id') as $orderId => $lines) {
            $o = $orders[$orderId] ?? null;
            if (! $o || ! $o->isLive() || $o->status === 'held' || ! ItemEntry::coursesEnabled($o)) {
                continue;
            }
            foreach ($lines->filter(fn ($l) => $l->course_no > $o->firedFor((int) $l->guest_number))->groupBy('course_no')->sortKeys() as $n => $g) {
                $out[] = ['order_id' => (int) $orderId, 'label' => $o->table?->label ? 'Table '.$o->table->label : ($o->tab_name ?: 'Quick receipt'), 'waiter' => $o->waiter?->name,
                    'course_no' => (int) $n, 'course_name' => ItemEntry::courseName((int) $n), 'count' => $g->count()];
            }
        }

        return $out;
    }

    /** Lines sent today, by item and hour. Shows where the rushes were. @return array{hours: list<int>, rows: list<array<string, mixed>>} */
    private function hourly(): array
    {
        $rows = OrderItem::whereNotNull('sent_at')->where('sent_at', '>=', now()->startOfDay())->where('is_modifier', false)->where('is_comment', false)->get(['name', 'qty', 'sent_at']);
        $by = [];
        foreach ($rows as $r) {
            $h = (int) $r->sent_at->format('G');
            $by[$r->name][$h] = ($by[$r->name][$h] ?? 0) + (float) $r->qty;
        }
        $hours = $rows->isEmpty() ? [] : range(min(array_map(fn ($b) => min(array_keys($b)), $by)), max(array_map(fn ($b) => max(array_keys($b)), $by)));
        $list = [];
        foreach ($by as $name => $counts) {
            $list[] = ['name' => $name, 'counts' => array_map(fn ($h) => $counts[$h] ?? 0, $hours), 'total' => array_sum($counts)];
        }
        usort($list, fn ($a, $b) => $b['total'] <=> $a['total']);

        return ['hours' => $hours, 'rows' => $list];
    }

    // ------------------------------------------------------------------ actions

    /** Active staff who hold KITCHEN_COOK: the people a line can be assigned to. @return list<array{id: int, name: string}> */
    public function chefs(): array
    {
        return Staff::where('is_active', true)->whereIn('id', DB::table('staff_permissions')->where('permission_code', 'KITCHEN_COOK')->pluck('staff_id'))->orderBy('name')->get(['id', 'name'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all();
    }

    private function isChef(Staff $s): bool
    {
        return DB::table('staff_permissions')->where('staff_id', $s->id)->where('permission_code', 'KITCHEN_COOK')->exists();
    }

    /** Who gets the line: the chosen chef, else the person at the screen when they cook, else nobody (or an error when a chef is required). */
    private function resolveChef(Staff $at, ?int $chefId, bool $required): ?int
    {
        if ($chefId) {
            $chef = Staff::where('is_active', true)->find($chefId);
            if (! $chef || ! $this->isChef($chef)) {
                throw new ApiException('Choose a chef from the list.', 'CHEF_INVALID', 422);
            }

            return $chef->id;
        }
        if ($this->isChef($at)) {
            return $at->id;
        }
        if ($required) {
            throw new ApiException('Choose which chef is preparing this first.', 'CHEF_REQUIRED', 422);
        }

        return null;
    }

    public function setStatus(Staff $staff, int $lineId, string $status, ?int $chefId = null): OrderItem
    {
        if (! in_array($status, self::FLOW, true)) {
            throw new ApiException('Unknown status.', 'BAD_VALUE', 422);
        }
        $cfg = KitchenSettings::get();

        $readyFor = null;
        $line = DB::transaction(function () use ($staff, $lineId, $status, $chefId, $cfg, &$readyFor) {
            $line = OrderItem::lockForUpdate()->find($lineId);
            if (! $line || $line->is_modifier || $line->status === OrderItem::NEW) {
                throw new ApiException('That item is not on the kitchen display.', 'NOT_FOUND', 404);
            }
            $order = Order::find($line->order_id);
            if (! $order || ! $order->isLive()) {
                throw new ApiException('That order is closed.', 'ORDER_NOT_EDITABLE', 409);
            }
            if ($line->status === $status && ! ($chefId && $line->chef_id !== $chefId && in_array($status, ['cooking', 'ready'], true))) {
                return $line;
            }
            if ($status === 'served' && $cfg['serve_mode'] === 'dispatch' && $line->status !== 'ready') {
                throw new ApiException('Mark it ready in the kitchen first; the dispatch screen serves what is ready.', 'NOT_READY', 409);
            }
            $before = $line->status;
            $patch = ['status' => $status, 'cooking_at' => $status === 'queued' ? null : ($line->cooking_at ?? now()), 'served_at' => $status === 'served' ? now() : null,
                'ready_at' => in_array($status, ['ready', 'served'], true) ? ($line->ready_at ?? now()) : null];
            if ($status === 'queued') {
                $patch += ['chef_id' => null, 'assigned_at' => null];
            } elseif (in_array($status, ['cooking', 'ready'], true) && ($chefId || ! $line->chef_id)) {
                $chef = $this->resolveChef($staff, $chefId, $cfg['require_chef']);
                if ($chef && $chef !== $line->chef_id) {
                    $patch += ['chef_id' => $chef, 'assigned_at' => now()];
                }
            } elseif ($status === 'served' && ! $line->chef_id && $cfg['require_chef'] && $before !== 'ready') {
                $patch += ['chef_id' => $this->resolveChef($staff, $chefId, true), 'assigned_at' => now()];
            }
            $line->forceFill($patch)->saveQuietly();
            if ($status === 'ready' && $before !== 'ready' && $order->waiter_id) {
                $readyFor = [(int) $order->waiter_id, $line->name, $order->table?->label ? 'Table '.$order->table->label : ($order->tab_name ?: 'Quick receipt'), (int) $order->id];
            }
            if (in_array($status, ['ready', 'served'], true)) {
                \App\Services\Sync\Journal::kitchenPrepared($line);
            }
            OrderItem::where('parent_id', $line->id)->update(['status' => $status]);
            $order->increment('revision');
            AuditLogger::log(AuditEvents::KITCHEN_ITEM_STATUS, $order->id, ['item' => $line->name, 'from' => $before, 'to' => $status, 'chef_id' => $patch['chef_id'] ?? $line->chef_id], null, $staff->id, [
                'entity_type' => 'order_item', 'entity_id' => $line->id, 'before' => ['status' => $before], 'after' => ['status' => $status],
            ]);

            return $line->refresh();
        });
        $readyFor && \App\Services\Push\Notifier::toStaff($readyFor[0], 'item.ready', $readyFor[1].' is ready', $readyFor[2], ['order_id' => $readyFor[3]]);
        $this->autoServe();

        return $line->refresh();
    }

    /**
     * The kitchen is finished with these items (the chef ticked them): they become READY. They are served by the dispatch screen,
     * or by themselves after the delay, according to the Back Office setting.
     *
     * @param  list<int>  $lineIds
     */
    public function bumpItems(Staff $staff, array $lineIds, ?int $chefId = null): int
    {
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        if ($lineIds === []) {
            throw new ApiException('Choose at least one item.', 'BAD_VALUE', 422);
        }
        DB::transaction(function () use ($staff, $lineIds, $chefId) {
            foreach ($lineIds as $id) {
                $l = OrderItem::find($id);
                if ($l && in_array($l->status, ['ready', 'served'], true)) {
                    continue;
                }
                $this->setStatus($staff, $id, 'ready', $chefId);
            }
        });

        return count($lineIds);
    }

    /** Dispatch: ready items go to the guest. */
    public function serveItems(Staff $staff, array $lineIds): int
    {
        $n = 0;
        DB::transaction(function () use ($staff, $lineIds, &$n) {
            foreach (array_unique(array_map('intval', $lineIds)) as $id) {
                $l = OrderItem::find($id);
                if (! $l || $l->status === 'served' || $l->status === OrderItem::NEW) {
                    continue;
                }
                $this->setStatus($staff, $id, 'served');
                $n++;
            }
        });
        if ($n === 0) {
            throw new ApiException('Nothing to serve.', 'NOT_FOUND', 404);
        }

        return $n;
    }

    /** Dispatch: every ready line of an order is served. */
    public function serveOrder(Staff $staff, int $orderId): int
    {
        $ids = OrderItem::where('order_id', $orderId)->where('status', 'ready')->where('is_modifier', false)->pluck('id')->all();
        if (! $ids) {
            throw new ApiException('That order has nothing ready to serve.', 'NOT_FOUND', 404);
        }

        return $this->serveItems($staff, $ids);
    }

    /** Ready lines become served once their delay is up (auto mode). Called on every board read and by `kitchen:autoserve`. @return int lines served */
    public function autoServe(): int
    {
        $cfg = KitchenSettings::get();
        if ($cfg['serve_mode'] !== 'auto') {
            return 0;
        }
        $due = OrderItem::where('status', 'ready')->where('is_modifier', false)->where('ready_at', '<=', now()->subSeconds($cfg['auto_serve_seconds']))->pluck('id');
        if ($due->isEmpty()) {
            return 0;
        }
        $orders = OrderItem::whereIn('id', $due)->pluck('order_id')->unique();
        DB::transaction(function () use ($due, $orders) {
            OrderItem::where(fn ($q) => $q->whereIn('id', $due)->orWhereIn('parent_id', $due))->where('status', 'ready')->update(['status' => 'served', 'served_at' => now()]);
            Order::whereIn('id', $orders)->increment('revision');
        });

        return $due->count();
    }

    /** Bumps every open ticket of an order (or of one production place): all its sent items count as served. Courses still waiting are not touched. */
    public function bumpOrder(Staff $staff, int $orderId, ?int $chefId = null, ?int $place = null): int
    {
        // A station bumps only its own production place's tickets; the other places bump theirs.
        $jobs = PrintJob::where('kind', 'kitchen')->where('order_id', $orderId)->whereNull('bumped_at')->orderBy('id')->get()
            ->filter(fn (PrintJob $j) => $place === null || self::placeOf($j) === $place)->pluck('id');
        if ($jobs->isEmpty()) {
            throw new ApiException('That order has nothing on the kitchen screen.', 'NOT_FOUND', 404);
        }
        DB::transaction(function () use ($staff, $jobs, $chefId) {
            foreach ($jobs as $id) {
                $this->bump($staff, $id, $chefId);
            }
        });

        return $jobs->count();
    }

    /** The kitchen releases a waiting course ("Fire course 2") for an order. */
    public function fireCourse(Staff $staff, int $orderId, int $course): void
    {
        DB::transaction(function () use ($staff, $orderId, $course) {
            $order = Order::lockForUpdate()->find($orderId) ?? throw new ApiException('Order not found.', 'NOT_FOUND', 404);
            if (! $order->isLive() || $order->status === 'held') {
                throw new ApiException('That order is closed or on hold.', 'ORDER_NOT_EDITABLE', 409);
            }
            if (Payment::hasPending($order->id)) {
                throw new ApiException('A payment is waiting for the guest on this order. Try again in a moment.', 'PAYMENT_PENDING', 409);
            }
            app(OrderService::class)->fireCourse($order, $staff, $course);
            $order->increment('revision');
        });
    }

    /** The kitchen is finished with the ticket: every line becomes ready (and, with a chef required, must have one). It can be recalled for a while. */
    public function bump(Staff $staff, int $jobId, ?int $chefId = null): void
    {
        DB::transaction(function () use ($staff, $jobId, $chefId) {
            $job = PrintJob::lockForUpdate()->where('kind', 'kitchen')->find($jobId) ?? throw new ApiException('Ticket not found.', 'NOT_FOUND', 404);
            if ($job->bumped_at) {
                return;
            }
            $ids = OrderItem::where('ticket_id', $job->id)->where('is_modifier', false)->whereNotIn('status', ['ready', 'served'])->pluck('id');
            foreach ($ids as $id) {
                $this->setStatus($staff, $id, 'ready', $chefId);
            }
            $job->forceFill(['bumped_at' => now(), 'bumped_by_staff_id' => $staff->id])->save();
            Order::where('id', $job->order_id)->increment('revision');
            AuditLogger::log(AuditEvents::KITCHEN_TICKET_BUMPED, $job->order_id, ['ticket_id' => $job->id], null, $staff->id, ['entity_type' => 'print_job', 'entity_id' => $job->id]);
        });
        $this->autoServe();
    }

    /** Dispatch: every ready line on the ticket is served. */
    public function serveTicket(Staff $staff, int $jobId): int
    {
        $job = PrintJob::where('kind', 'kitchen')->find($jobId) ?? throw new ApiException('Ticket not found.', 'NOT_FOUND', 404);
        $ids = OrderItem::where('ticket_id', $job->id)->where('status', 'ready')->where('is_modifier', false)->pluck('id')->all();
        if (! $ids) {
            throw new ApiException('Nothing on that ticket is ready to serve.', 'NOT_FOUND', 404);
        }

        return $this->serveItems($staff, $ids);
    }

    public function recall(Staff $staff, int $jobId): void
    {
        DB::transaction(function () use ($staff, $jobId) {
            $job = PrintJob::lockForUpdate()->where('kind', 'kitchen')->find($jobId) ?? throw new ApiException('Ticket not found.', 'NOT_FOUND', 404);
            if (! $job->bumped_at) {
                return;
            }
            $order = Order::find($job->order_id);
            if (! $order || ! $order->isLive()) {
                throw new ApiException('That order is closed, so the ticket cannot come back.', 'ORDER_NOT_EDITABLE', 409);
            }
            OrderItem::where('ticket_id', $job->id)->update(['status' => 'queued', 'served_at' => null, 'cooking_at' => null, 'ready_at' => null, 'chef_id' => null, 'assigned_at' => null]);
            $job->forceFill(['bumped_at' => null, 'bumped_by_staff_id' => null])->save();
            $order->increment('revision');
            AuditLogger::log(AuditEvents::KITCHEN_TICKET_RECALLED, $job->order_id, ['ticket_id' => $job->id], null, $staff->id, ['entity_type' => 'print_job', 'entity_id' => $job->id]);
        });
    }

    /** The kitchen has seen a cancel ticket. */
    public function acknowledgeCancel(Staff $staff, int $jobId): void
    {
        $job = PrintJob::where('kind', 'kitchen_cancel')->find($jobId) ?? throw new ApiException('Cancel ticket not found.', 'NOT_FOUND', 404);
        $job->forceFill(['bumped_at' => $job->bumped_at ?? now(), 'bumped_by_staff_id' => $job->bumped_by_staff_id ?? $staff->id])->save();
    }

    /**
     * The chef re-weighs a cooked weighed item. Same rules as the order screen (flagged items only, a reason, F_DP or a PIN
     * from someone holding it), and the price follows the new weight.
     */
    public function adjustWeight(Staff $staff, int $lineId, float $netKg, string $reason, ?string $pin): void
    {
        $by = $this->auth->require($staff, ['F_DP'], $pin, 'change the weight of a cooked item');
        DB::transaction(function () use ($staff, $by, $lineId, $netKg, $reason) {
            $probe = OrderItem::findOrFail($lineId);
            $order = Order::lockForUpdate()->findOrFail($probe->order_id);
            if (! $order->isLive()) {
                throw new ApiException('That order is closed.', 'ORDER_NOT_EDITABLE', 409);
            }
            if (Payment::hasPending($order->id)) {
                throw new ApiException('A payment is waiting for the guest on this order. Try again in a moment.', 'PAYMENT_PENDING', 409);
            }
            app(OrderService::class)->adjustWeight($order, $by ?? $staff, $lineId, $netKg, $reason, []);
            app(AdjustmentService::class)->sync($order);
            $order->increment('revision');
        });
    }

    /** @return array<string, mixed> */
    public function recipe(int $itemId, float $qty): array
    {
        $item = Item::with('recipe')->findOrFail($itemId);
        $ing = \App\Models\Catalog\Ingredient::whereIn('id', $item->recipe->pluck('ingredient_id'))->get()->keyBy('id');

        return [
            'name' => $item->name, 'weighed' => (bool) $item->is_weighed, 'qty' => $qty,
            'rows' => $item->recipe->map(fn ($c) => [
                'name' => $ing[$c->ingredient_id]->name ?? '?', 'unit' => $ing[$c->ingredient_id]->unit ?? '', 'per_unit' => (float) $c->qty, 'for_qty' => round((float) $c->qty * $qty, 4),
            ])->values()->all(),
        ];
    }
}

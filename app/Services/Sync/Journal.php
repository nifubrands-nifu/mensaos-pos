<?php

namespace App\Services\Sync;

use App\Models\CashMovement;
use App\Models\HouseAccount;
use App\Models\HouseAccountEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Staff;
use App\Models\TillShift;
use App\Services\Orders\TotalsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The POS's durable journal for the Back Office. Model events write a row to sync_outbox in the same database, so a fact is
 * recorded even if the back office is unreachable for days; SyncService sends them later. Recording can never break a till
 * operation: any failure is logged and swallowed. Nothing is recorded when sync is not configured (POS_SYNC_URL empty).
 * Event types and payloads: docs/SYNC_CONTRACT.md.
 */
final class Journal
{
    public static function register(): void
    {
        Order::updated(function (Order $o) {
            if ($o->wasChanged('status') && $o->status === 'closed') {
                self::safely(fn () => self::orderClosed($o));
            } elseif ($o->wasChanged('status') && $o->status === 'voided') {
                self::safely(fn () => self::orderVoided($o));
            }
        });
        Payment::saved(function (Payment $p) {
            if ($p->status === Payment::SUCCEEDED && ($p->wasRecentlyCreated || $p->wasChanged('status'))) {
                self::safely(fn () => self::record('payment.succeeded', "payment.succeeded:{$p->id}", $p->completed_at ?? now(), [
                    'payment_id' => $p->id, 'order_id' => $p->order_id, 'method' => $p->method, 'tender_label' => $p->tender_label, 'amount_cents' => self::cents($p->amount),
                    'shift_id' => $p->shift_id, 'paid_at' => ($p->completed_at ?? now())->toIso8601String(), 'currency' => $p->currency, 'reference' => $p->merchant_ref,
                ]));
            }
        });
        Refund::saved(function (Refund $r) {
            if ($r->status === 'succeeded' && ($r->wasRecentlyCreated || $r->wasChanged('status'))) {
                self::safely(fn () => self::record('refund.issued', "refund.issued:{$r->id}", now(), [
                    'refund_id' => $r->id, 'payment_id' => $r->payment_id, 'order_id' => $r->order_id, 'amount_cents' => self::cents($r->amount), 'method' => $r->method, 'reason' => $r->reason,
                ]));
            }
        });
        TillShift::created(fn (TillShift $s) => self::safely(fn () => self::record('shift.opened', "shift.opened:{$s->id}", $s->opened_at ?? now(), [
            'shift_id' => $s->id, 'cashier' => Staff::find($s->cashier_id)?->name, 'cashier_code' => Staff::find($s->cashier_id)?->external_code, 'opened_at' => ($s->opened_at ?? now())->toIso8601String(), 'opening_cents' => self::cents($s->opening_float), 'open_note' => $s->open_note,
        ])));
        TillShift::updated(function (TillShift $s) {
            if ($s->wasChanged('status') && $s->status === 'closed') {
                self::safely(fn () => self::record('shift.closed', "shift.closed:{$s->id}", $s->closed_at ?? now(), [
                    'shift_id' => $s->id, 'cashier' => Staff::find($s->cashier_id)?->name, 'cashier_code' => Staff::find($s->cashier_id)?->external_code, 'opened_at' => $s->opened_at?->toIso8601String(), 'closed_at' => ($s->closed_at ?? now())->toIso8601String(),
                    'opening_cents' => self::cents($s->opening_float), 'expected_cents' => self::cents($s->expected_cash), 'counted_cents' => self::cents($s->counted_cash), 'variance_cents' => self::cents($s->variance), 'note' => $s->note,
                    'count_result' => $s->count_result, 'count_attempts' => (int) $s->count_attempts, 'counts' => \App\Models\TillShiftCount::where('shift_id', $s->id)->orderBy('attempt')->get()->map(fn ($c) => ['attempt' => (int) $c->attempt, 'amount_cents' => self::cents($c->amount), 'at' => $c->created_at?->toIso8601String()])->all(),
                    'shortage_cents' => $s->count_result === 'short' ? abs(self::cents($s->variance)) : 0, 'surplus_cents' => $s->count_result === 'over' ? self::cents($s->variance) : 0,
                ]));
            }
        });
        HouseAccountEntry::created(function (HouseAccountEntry $e) {
            self::safely(function () use ($e) {
                $a = HouseAccount::find($e->account_id);
                self::record($e->type === 'charge' ? 'house.charge' : 'house.repayment', "house.entry:{$e->id}", $e->created_at ?? now(), [
                    'entry_id' => $e->id, 'type' => $e->type, 'account_code' => $a?->external_code, 'account_name' => $a?->name, 'kind' => $a?->kind,
                    'employee' => $a?->staff_id ? Staff::find($a->staff_id)?->name : null, 'amount_cents' => self::cents($e->amount), 'order_id' => $e->order_id,
                    'method' => $e->method, 'note' => $e->note, 'shift_id' => $e->shift_id, 'at' => ($e->created_at ?? now())->toIso8601String(),
                ]);
            });
        });
        \App\Models\AttendanceEvent::created(function (\App\Models\AttendanceEvent $a) {
            self::safely(function () use ($a) {
                $staff = Staff::find($a->staff_id);
                $session = \App\Models\AttendanceSession::find($a->session_id);
                if (! $session) {
                    return;
                }
                self::record($a->event === 'CLOCK_IN' ? 'attendance.clock_in' : 'attendance.clock_out', "attendance:{$a->uuid}", $a->occurred_at ?? now(), [
                    'session_id' => $session->uuid, 'employee_code' => $staff?->external_code, 'employee_name' => $staff?->name, 'source' => $a->source, 'at' => ($a->occurred_at ?? now())->toIso8601String(),
                ]);
            });
        });
        \App\Models\Tip::created(fn (\App\Models\Tip $t) => self::safely(fn () => self::record('tip.recorded', "tip.recorded:{$t->id}", $t->created_at ?? now(), [
            'tip_id' => $t->id, 'order_id' => $t->order_id, 'payment_id' => $t->payment_id, 'kind' => $t->kind, 'method' => $t->method, 'tender_label' => $t->tender_label, 'amount_cents' => self::cents($t->amount),
            'currency' => $t->currency, 'shift_id' => $t->shift_id, 'waiter' => $t->waiter_id ? Staff::find($t->waiter_id)?->name : null, 'recorded_by' => Staff::find($t->staff_id)?->name, 'at' => ($t->created_at ?? now())->toIso8601String(),
        ])));
        \App\Models\Tip::updated(function (\App\Models\Tip $t) {
            if ($t->wasChanged('voided_at') && $t->voided_at) {
                self::safely(fn () => self::record('tip.cancelled', "tip.cancelled:{$t->id}", $t->voided_at, ['tip_id' => $t->id, 'voided_at' => $t->voided_at->toIso8601String(), 'reason' => $t->voided_reason]));
            }
        });
        // Food and drink removed with a write-off (the cost put on the house, a waiter or an employee). saveQuietly sets the fields, then delete() fires this.
        OrderItem::deleted(function (OrderItem $i) {
            if ($i->write_off_type && ! $i->is_modifier) {
                self::safely(fn () => self::writeOff($i));
            }
        });
        \App\Models\FiscalReceipt::saved(fn (\App\Models\FiscalReceipt $r) => self::safely(fn () => self::record('fiscal.receipt', "fiscal.receipt:{$r->id}:{$r->status}:".(int) $r->attempts, now(), [
            'receipt_id' => $r->id, 'order_id' => $r->order_id, 'plugin_id' => $r->plugin_id, 'status' => $r->status, 'attempts' => (int) $r->attempts, 'reference' => $r->reference, 'error' => $r->last_error,
            'created_at' => $r->created_at?->toIso8601String(), 'submitted_at' => $r->submitted_at?->toIso8601String(), 'at' => now()->toIso8601String(),
        ])));
        // Smart Ops: the sensitive things people do on the till (voids, reprints, refunds, discounts, no-sales) reach the owner as they happen.
        \App\Models\AuditLog::created(function (\App\Models\AuditLog $a) {
            self::safely(function () use ($a) {
                $e = \App\Services\SmartOps\LiveOps::sensitiveEvent($a);
                $e && self::record('ops.sensitive', "ops.sensitive:{$a->id}", $a->created_at ?? now(), $e);
            });
        });
        CashMovement::created(fn (CashMovement $m) => self::safely(fn () => self::record('cash.movement', "cash.movement:{$m->id}", $m->created_at ?? now(), [
            'movement_id' => $m->id, 'shift_id' => $m->shift_id, 'type' => $m->type, 'type_code' => $m->type_code, 'type_name' => $m->type_name, 'reference' => $m->reference, 'amount_cents' => self::cents($m->amount), 'reason' => $m->reason,
        ])));
    }

    public static function enabled(): bool
    {
        return (string) config('pos.sync.url') !== '' && (string) config('pos.sync.token') !== '';
    }

    /** @param array<string, mixed> $payload */
    public static function record(string $type, string $eventId, mixed $at, array $payload): void
    {
        if (! self::enabled()) {
            return;
        }
        DB::table('sync_outbox')->insertOrIgnore([
            'event_id' => $eventId, 'type' => $type, 'occurred_at' => ($at instanceof \DateTimeInterface ? $at : now())->format('Y-m-d H:i:s'), 'payload' => json_encode($payload), 'created_at' => now(),
        ]);
        if (in_array($type, ['order.closed', 'order.voided', 'payment.succeeded', 'refund.issued'], true)) {
            self::pushSoon();
        }
    }

    private static bool $pushQueued = false;

    /**
     * A sale is sent to the Back Office as soon as the till has answered the cashier, so stock and sales there are up to date at once instead of at the
     * next 30-second run. Once per request, after the response, never allowed to fail the sale, and skipped when a run is already sending (the Back Office
     * ignores an event it has already had, so a double send is harmless). Switch off with POS_SYNC_PUSH_ON_CLOSE=false.
     */
    private static function pushSoon(): void
    {
        if (self::$pushQueued || ! config('pos.sync.push_on_close', true) || app()->runningUnitTests()) {
            return;
        }
        self::$pushQueued = true;
        app()->terminating(function () {
            self::$pushQueued = false;
            try {
                $lock = \Illuminate\Support\Facades\Cache::lock('sync.push.now', 25);
                if ($lock->get()) {
                    try {
                        app(SyncService::class)->push();
                    } finally {
                        $lock->release();
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Immediate push failed: '.$e->getMessage());
            }
        });
    }

    private static function orderClosed(Order $o): void
    {
        $t = app(TotalsService::class)->forOrder($o->load(['items', 'discounts']));
        $rows = OrderItem::where('order_id', $o->id)->where('is_modifier', false)->where('is_comment', false)->whereNull('delete_reason_code')->orderBy('id')->get();
        $ids = $rows->pluck('item_id')->filter()->unique()->values();
        $skus = $ids->isEmpty() ? collect() : DB::table('items')->whereIn('id', $ids)->pluck('sku', 'id');
        // An item can sit in several categories; reports use the first it was listed in.
        $cats = $ids->isEmpty() ? collect() : DB::table('category_items')->join('categories', 'categories.id', '=', 'category_items.category_id')
            ->whereIn('category_items.item_id', $ids)->orderBy('category_items.id')->get(['category_items.item_id', 'categories.name'])->unique('item_id')->pluck('name', 'item_id');
        // Where each item is made, by the Back Office's code for the place: the Back Office takes stock out of the store that serves that place, and nothing else decides it.
        $placeOf = $ids->isEmpty() ? collect() : DB::table('items')->join('production_places', 'production_places.id', '=', 'items.production_place_id')->whereIn('items.id', $ids)
            ->selectRaw('items.id as iid, coalesce(production_places.external_code, production_places.code) as pc')->pluck('pc', 'iid');
        // An option made at a place of its own names that place; one made with the main item names none (it follows the item).
        $optPlace = DB::table('modifier_options')->join('modifier_groups', 'modifier_groups.id', '=', 'modifier_options.modifier_group_id')
            ->leftJoin('production_places as gp', 'gp.id', '=', 'modifier_groups.production_place_id')->leftJoin('production_places as op', 'op.id', '=', 'modifier_options.production_place_id')
            ->selectRaw('modifier_options.id as oid, coalesce(op.external_code, op.code, case when modifier_groups.cook_together = 0 then coalesce(gp.external_code, gp.code) end) as pc')->pluck('pc', 'oid');
        // The choices made on each line (toppings, extras, removed ingredients) so the Back Office can take their stock out too. Containers (weighed items) are not choices.
        $mods = $rows->isEmpty() ? collect() : OrderItem::whereIn('parent_id', $rows->pluck('id'))->where('is_modifier', true)->whereNotNull('option_id')->whereNull('delete_reason_code')->orderBy('id')->get()->groupBy('parent_id');
        $lines = $rows->map(fn ($i) => ['name' => $i->name, 'sku' => $i->item_id ? ($skus[$i->item_id] ?? null) : null, 'category' => $i->item_id ? ($cats[$i->item_id] ?? null) : null, 'production_place' => $i->item_id ? ($placeOf[$i->item_id] ?? null) : null,
            'size' => $i->size_name, 'qty' => (float) $i->qty, 'unit_price_cents' => self::cents($i->unit_price), 'total_cents' => (int) round($i->qty * self::cents($i->unit_price)),
            'modifiers' => $mods->get($i->id, collect())->map(fn ($m) => ['name' => $m->name, 'qty' => (float) $m->qty, 'default_qty' => (float) $m->default_qty, 'half' => (bool) $m->half, 'production_place' => $optPlace[$m->option_id] ?? null])->values()->all()])->all();
        self::record('order.closed', "order.closed:{$o->id}", $o->closed_at ?? now(), [
            'order_id' => $o->id, 'order_type' => $o->order_type, 'order_type_code' => $o->order_type_code, 'waiter' => $o->waiter?->name, 'table' => $o->table?->label ?? $o->tab_name, 'guests' => $o->guest_count,
            'opened_at' => $o->opened_at?->toIso8601String(), 'closed_at' => ($o->closed_at ?? now())->toIso8601String(), 'currency' => (string) config('pos.currency'),
            'subtotal_cents' => TotalsService::cents($t['subtotal']), 'discount_cents' => TotalsService::cents($t['discount']), 'fee_cents' => TotalsService::cents($t['surcharge']),
            'tax_cents' => TotalsService::cents($t['tax']), 'tax_lines' => array_map(fn ($x) => ['code' => $x['code'], 'name' => $x['name'], 'kind' => $x['kind'], 'rate' => $x['rate'], 'inclusive' => $x['inclusive'], 'taxable_cents' => $x['taxable_cents'], 'amount_cents' => $x['amount_cents']], (array) ($t['taxes'] ?? [])), 'total_cents' => TotalsService::cents($t['total']),
            'shift_id' => Payment::where('order_id', $o->id)->where('status', Payment::SUCCEEDED)->orderByDesc('id')->value('shift_id'),
            'config_version' => SyncConfig::version(), 'lines' => $lines,
        ] + (($loy = \App\Services\Loyalty\LoyaltyDesk::forJournal($o)) ? (($loy['ref'] ? ['customer' => $loy['ref']] : []) + ['loyalty' => $loy]) : [])
          + (($er = \App\Services\Loyalty\LoyaltyDesk::receiptFor($o)) ? ['eceipt' => $er] : []));
        self::complimentary($o, $t);
    }

    /** What a chef finished: sent once, when an item first becomes ready with a chef on it. */
    public static function kitchenPrepared(OrderItem $l): void
    {
        self::safely(function () use ($l) {
            if (! $l->chef_id || ! $l->ready_at) {
                return;
            }
            self::record('kitchen.prepared', "kitchen.prepared:{$l->id}", $l->ready_at, [
                'line_id' => $l->id, 'order_id' => $l->order_id, 'item' => $l->name, 'qty' => (float) $l->qty, 'chef' => Staff::find($l->chef_id)?->name, 'chef_code' => Staff::find($l->chef_id)?->external_code,
                'cooking_at' => $l->cooking_at?->toIso8601String(), 'ready_at' => $l->ready_at->toIso8601String(),
            ]);
        });
    }

    private static function lineMeta(OrderItem $i): array
    {
        $sku = $i->item_id ? DB::table('items')->where('id', $i->item_id)->value('sku') : null;
        $cat = $i->item_id ? DB::table('category_items')->join('categories', 'categories.id', '=', 'category_items.category_id')->where('category_items.item_id', $i->item_id)->orderBy('category_items.id')->value('categories.name') : null;

        return [$sku, $cat];
    }

    private static function writeOff(OrderItem $i): void
    {
        [$sku, $cat] = self::lineMeta($i);
        $o = Order::find($i->order_id);
        $reason = $i->delete_reason_code ? DB::table('deletion_reasons')->where('code', $i->delete_reason_code)->value('name') : null;
        self::record('writeoff.recorded', "writeoff:{$i->id}", $i->deleted_at ?? now(), [
            'line_id' => $i->id, 'order_id' => $i->order_id, 'source' => 'deleted', 'item' => $i->name, 'sku' => $sku, 'category' => $cat, 'qty' => (float) $i->qty, 'value_cents' => (int) round(self::cents($i->unit_price) * (float) $i->qty),
            'reason' => $reason ?? $i->delete_reason_code ?? 'No reason code', 'comment' => $i->delete_comment, 'bearer_type' => $i->write_off_type, 'bearer' => $i->cost_bearer_staff_id ? Staff::find($i->cost_bearer_staff_id)?->name : null,
            'by' => $i->deleted_by_staff_id ? Staff::find($i->deleted_by_staff_id)?->name : null, 'order_type' => $o?->order_type, 'at' => ($i->deleted_at ?? now())->toIso8601String(),
        ]);
    }

    /** Orders settled entirely without revenue (complimentary accounts): each line is given away at menu price. */
    private static function complimentary(Order $o, array $totals): void
    {
        $wr = 0;
        foreach (Payment::where('order_id', $o->id)->where('status', Payment::SUCCEEDED)->get() as $p) {
            $wr += \App\Services\Reports\ReportContext::isWithoutRevenue($p) ? self::cents($p->amount) : 0;
        }
        if (self::cents($totals['total']) <= 0 || $wr < self::cents($totals['total'])) {
            return;
        }
        foreach ($o->items->where('is_modifier', false)->where('is_comment', false) as $i) {
            $l = $totals['lines'][$i->id] ?? null;
            if (! $l) {
                continue;
            }
            [$sku, $cat] = self::lineMeta($i);
            self::record('writeoff.recorded', "writeoff.free:{$o->id}:{$i->id}", $o->closed_at ?? now(), [
                'line_id' => $i->id, 'order_id' => $o->id, 'source' => 'complimentary', 'item' => $i->name, 'sku' => $sku, 'category' => $cat, 'qty' => (float) $i->qty, 'value_cents' => self::cents($l['line_total']),
                'reason' => 'Without revenue', 'comment' => null, 'bearer_type' => 'house', 'bearer' => null, 'by' => null, 'order_type' => $o->order_type, 'at' => ($o->closed_at ?? now())->toIso8601String(),
            ]);
        }
    }

    private static function orderVoided(Order $o): void
    {
        self::record('order.voided', "order.voided:{$o->id}", $o->closed_at ?? now(), [
            'order_id' => $o->id, 'voided_at' => ($o->closed_at ?? now())->toIso8601String(), 'reason' => $o->getAttribute('void_reason'), 'waiter' => $o->waiter?->name,
        ]);
    }

    private static function cents(mixed $v): int
    {
        return (int) round(((float) $v) * 100);
    }

    public static function safely(\Closure $f): void
    {
        try {
            $f();
        } catch (Throwable $e) {
            Log::warning('Sync journal write failed', ['error' => $e->getMessage()]);
        }
    }
}

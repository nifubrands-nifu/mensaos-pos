<?php

namespace App\Services\Sync;

use App\Models\Catalog\Item;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RestaurantTable;
use App\Models\Staff;
use App\Services\Delivery\DeliveryService;
use App\Services\Delivery\DeliverySettings;
use App\Services\Orders\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Orders guests place on the Back Office websites: taken as delivery, collection or table orders, sent to the kitchen at once, confirmed back,
 * and their progress reported so the guest's page follows the till. Never fails the sync: an offline Back Office just means nothing to take.
 */
class OnlineOrderSync
{
    /** @return array{taken: int, failed: int, reported: int} */
    public function run(callable $http): array
    {
        $out = ['taken' => 0, 'failed' => 0, 'reported' => 0];
        try {
            $res = $http()->get('online-orders');
            if ($res->ok() && $res->json('ok')) {
                $done = [];
                foreach ((array) $res->json('orders', []) as $o) {
                    try {
                        $this->take($o);
                        $done[] = (string) $o['ref'];
                        $out['taken']++;
                    } catch (\Throwable $e) {
                        $out['failed']++;
                        Log::warning('online order '.($o['ref'] ?? '?').' not taken: '.$e->getMessage());   // not confirmed, so the Back Office offers it again
                    }
                }
                $done && $http()->post('online-orders/ack', ['refs' => $done]);
            }
            $this->pushStock($http);
            $states = $this->states();
            if ($states) {
                $http()->post('online-orders/states', ['states' => $states]);
                $out['reported'] = count($states);
            }
        } catch (\Throwable $e) {
            Log::info('online orders: '.$e->getMessage());
        }

        return $out;
    }

    /** Tell the Back Office what is fully out of stock here (no balance left), so the websites stop offering it. A limited balance is not "sold out". */
    private function pushStock(callable $http): void
    {
        try {
            $skus = \App\Models\Catalog\OutOfStock::with('item:id,sku')->get()->filter(fn ($r) => $r->balance === null || (float) $r->balance <= 0)->map(fn ($r) => $r->item?->sku)->filter()->values()->all();
            $http()->post('online-orders/stock', ['skus' => $skus]);
        } catch (\Throwable $e) {
            Log::info('online stock: '.$e->getMessage());
        }
    }

    /** The person the order is entered as: someone who may create delivery orders (the Back Office System Admin always can). */
    private function actor(): Staff
    {
        return Staff::where('is_active', true)->get()->first(fn (Staff $s) => $s->hasPermission('DELIVERY_ORDER_MANAGE'))
            ?? throw new \RuntimeException('No active user may create delivery orders, so online orders cannot be entered.');
    }

    /** Take one order. Safe to repeat: an order already here is left alone. */
    public function take(array $o): Order
    {
        $pay = (array) ($o['payment'] ?? []);
        $ref = (string) $o['ref'];
        if ($have = Order::where('online_ref', $ref)->first()) {
            return $have;
        }
        $by = $this->actor();
        $cust = (array) ($o['customer'] ?? []);
        $name = (string) ($cust['name'] ?? '');
        $phone = (string) ($cust['phone'] ?? '');
        $payNote = match ($pay['method'] ?? 'cash') {
            'mpesa' => 'M-Pesa'.(($pay['status'] ?? '') === 'paid' ? ' PAID '.($pay['ref'] ?? '') : ''),
            'card' => 'Card online'.(($pay['status'] ?? '') === 'paid' ? ' PAID '.($pay['ref'] ?? '') : ''),
            'card_on_delivery' => 'Card on delivery / at the counter, NOT PAID YET',
            default => 'Cash, NOT PAID YET',
        };
        $comment = trim('ONLINE '.$ref.' · '.$payNote.(! empty($o['notes']) ? ' · '.$o['notes'] : ''));
        $mode = (string) $o['mode'];

        $order = DB::transaction(function () use ($o, $ref, $by, $name, $phone, $comment, $mode) {
            $svc = app(OrderService::class);
            $table = null;
            if ($mode === 'dine_in' && ! empty($o['as_tab'])) {
                // the general QR code: a tab in the guest's name, with the table they typed in
                $order = $svc->openNamed($by, 'tab', mb_substr($name !== '' ? $name : 'Guest', 0, 40).' · T'.($o['table'] ?? '?'), $phone ?: null, 1);
                $order->forceFill(['delivery_comment' => mb_substr($comment.' · TABLE '.($o['table'] ?? '?'), 0, 500)])->save();
            } elseif ($mode === 'dine_in') {
                $table = RestaurantTable::whereRaw('lower(label) = ?', [mb_strtolower((string) ($o['table'] ?? ''))])->first();
                try {
                    $order = $table ? $svc->openTable($by, $table->id, 1) : throw new \RuntimeException('Table not found');
                } catch (\Throwable) {
                    // the table is taken or unknown: the order still goes to the kitchen, as a named order the waiter can see
                    $order = $svc->openNamed($by, 'take_out', 'Table '.($o['table'] ?? '?'), $phone ?: null, 1);
                }
                $order->forceFill(['delivery_comment' => $comment])->save();
            } else {
                $minutes = max(0, (int) ceil((strtotime((string) ($o['promised_at'] ?? 'now')) - time()) / 60));
                $order = app(DeliveryService::class)->create($by, ['mode' => $mode === 'pickup' ? 'pickup' : 'delivery', 'customer_name' => $name, 'customer_phone' => $phone, 'address' => (array) ($o['address'] ?? []),
                    'promise_minutes' => $minutes, 'comment' => $comment, 'guests' => 1])['order'];
            }
            foreach (array_values((array) $o['lines']) as $i => $l) {
                $item = Item::with('sizeScale.sizes')->whereRaw('lower(sku) = ?', [mb_strtolower((string) $l['sku'])])->where('is_active', true)->first()
                    ?? throw new \RuntimeException('Item '.$l['sku'].' is not on this till.');
                $size = ($l['size'] ?? '') !== '' && $item->sizeScale ? $item->sizeScale->sizes->first(fn ($s) => mb_strtolower($s->name) === mb_strtolower($l['size'])) : null;
                $key = 'on-'.$ref.'-'.$i;
                $item->loadMissing('modifierGroups.options');
                $picked = [];
                foreach ((array) ($l['mods'] ?? []) as $m) {
                    $opt = $item->modifierGroups->first(fn ($g) => mb_strtolower((string) $g->external_code) === mb_strtolower((string) ($m['group'] ?? '')))
                        ?->options->first(fn ($x) => mb_strtolower($x->name) === mb_strtolower((string) ($m['option'] ?? '')));
                    $opt ?? throw new \RuntimeException('Choice '.($m['option'] ?? '?').' for '.$l['sku'].' is not on this till.');
                    $picked[] = ['option_id' => $opt->id, 'qty' => 1, 'price' => (float) ($m['price'] ?? 0)];
                }
                $svc->addItem($order->refresh(), $by, ['item_id' => $item->id, 'qty' => (int) $l['qty'], 'size_id' => $size?->id, 'client_key' => $key, 'modifiers' => array_map(fn ($p) => ['option_id' => $p['option_id'], 'qty' => 1], $picked)]);
                // the price the guest saw is the price on the bill
                OrderItem::where('order_id', $order->id)->where('client_key', $key)->update(['unit_price' => number_format((float) $l['unit'], 2, '.', '')]);
                $headId = OrderItem::where('order_id', $order->id)->where('client_key', $key)->value('id');
                foreach ($picked as $p) {
                    OrderItem::where('parent_id', $headId)->where('option_id', $p['option_id'])->update(['unit_price' => number_format($p['price'], 2, '.', '')]);
                }
                if (! empty($l['note'])) {
                    OrderItem::create(['order_id' => $order->id, 'parent_id' => OrderItem::where('order_id', $order->id)->where('client_key', $key)->value('id'), 'name' => mb_substr((string) $l['note'], 0, 120), 'qty' => 1, 'unit_price' => 0, 'is_comment' => true, 'status' => OrderItem::NEW, 'created_by_staff_id' => $by->id]);
                }
            }
            // what loyalty did on the website: the guest, the offers and combos, and the discount the guest was shown. The till's normal close then credits their
            // points and records the offers and combos at the Back Office, exactly as for an order identified at the counter.
            $loy = (array) ($o['loyalty'] ?? []);
            if ($loy && ((int) ($o['discount_cents'] ?? 0) > 0 || (int) ($loy['surcharge_cents'] ?? 0) > 0 || ! empty($loy['applied']) || ! empty($loy['combos']) || ! empty($loy['guest']))) {
                \App\Models\OrderLoyalty::updateOrCreate(['order_id' => $order->id], ['guest_ref' => $loy['guest'] ?? null, 'applied' => array_values((array) ($loy['applied'] ?? [])), 'combos' => array_values((array) ($loy['combos'] ?? [])),
                    'notes' => ['gifts' => (array) ($loy['gifts'] ?? []), 'messages' => (array) ($loy['messages'] ?? []), 'bonus_points' => (int) ($loy['bonus_points'] ?? 0), 'redeemed_points' => (int) ($loy['redeem_points'] ?? 0)]]);
                if ((int) ($o['discount_cents'] ?? 0) > 0) {
                    \App\Models\Discount::create(['order_id' => $order->id, 'type' => 'fixed_amount', 'source' => 'manual', 'value' => ((int) $o['discount_cents']) / 100, 'stackable' => true, 'sign' => -1,
                        'label' => mb_substr((string) ($loy['label'] ?? 'Loyalty'), 0, 120), 'kind' => 'loyalty', 'detail' => ['mode' => 'fixed_amount', 'guest' => $loy['guest'] ?? null, 'online_ref' => $ref], 'applied_by_staff_id' => $by->id]);
                }
            }
            if ((int) ($loy['surcharge_cents'] ?? 0) > 0) {   // a campaign surcharge the guest was shown
                \App\Models\Discount::create(['order_id' => $order->id, 'type' => 'fixed_amount', 'source' => 'manual', 'value' => ((int) $loy['surcharge_cents']) / 100, 'stackable' => true, 'sign' => 1,
                    'label' => 'Surcharge', 'kind' => 'loyalty', 'detail' => ['mode' => 'fixed_amount', 'guest' => $loy['guest'] ?? null, 'surcharge' => true, 'online_ref' => $ref], 'applied_by_staff_id' => $by->id]);
            }
            $order->forceFill(['online_ref' => $ref, 'online_etims' => (bool) ($o['etims'] ?? false)])->save();
            // the delivery fee the guest was shown, as the configured fee item
            if ($mode === 'delivery' && (int) ($o['fee_cents'] ?? 0) > 0) {
                $cfg = DeliverySettings::get();
                $feeItem = $cfg['fee_item_code'] !== '' ? Item::where('sku', $cfg['fee_item_code'])->first() : null;
                if ($feeItem) {
                    OrderItem::create(['order_id' => $order->id, 'item_id' => $feeItem->id, 'name' => $feeItem->name, 'qty' => 1, 'unit_price' => number_format($o['fee_cents'] / 100, 2, '.', ''), 'status' => 'served', 'sent_at' => now(), 'served_at' => now(),
                        'created_by_staff_id' => $by->id, 'entry_source' => 'delivery_fee', 'course_no' => 1]);
                } else {
                    $order->forceFill(['delivery_comment' => mb_substr($comment.' · Delivery fee '.number_format($o['fee_cents'] / 100, 2).' (no delivery fee item is set, add it to the bill)', 0, 500)])->save();
                }
                $order->forceFill(['delivery_fee_cents' => (int) $o['fee_cents']])->save();
            }
            $mode === 'dine_in' ? $svc->fire($order->refresh(), $by) : app(DeliveryService::class)->startPreparation($by, $order->id);

            return $order;
        });
        // outside the transaction: a payment that cannot be recorded never loses the order, it just waits for the cashier
        ! empty($o['settle']) && $this->settle($order->refresh(), $by, $pay);

        return $order->refresh();
    }

    /** Money the guest already paid online becomes the payment on the till, so the order settles (and, when the website wants it, is reported to eTIMS). */
    private function settle(Order $order, Staff $by, array $pay): void
    {
        if (($pay['status'] ?? '') !== 'paid' || ! in_array($pay['method'] ?? '', ['mpesa', 'card'], true)) {
            return;
        }
        try {
            DB::transaction(function () use ($order, $by, $pay) {
                $mpesa = ($pay['method'] ?? '') === 'mpesa';
                app(\App\Services\Payments\LedgerPayments::class)->recordOnline($order->refresh(), $by, $mpesa ? 'mobile_money' : 'card', $mpesa ? 'M-Pesa (online order)' : 'Card (online order)',
                    ! empty($pay['ref']) ? mb_substr((string) $pay['ref'], 0, 100) : null, 'online-'.$order->online_ref);
                app(\App\Services\Payments\PaymentService::class)->settle($order->refresh(), $by);   // no shift involved: a guest cannot open one
            });
        } catch (\Throwable $e) {
            Log::warning('online order '.$order->online_ref.' paid online but not settled here: '.$e->getMessage());
            $order->forceFill(['delivery_comment' => mb_substr(($order->delivery_comment ?? '').' · PAID ONLINE, settle at the till ('.$e->getMessage().')', 0, 500)])->save();
        }
    }

    /** How each online order stands on this till: ref => state. @return array<string, string> */
    public function states(): array
    {
        $out = [];
        foreach (Order::whereNotNull('online_ref')->where('opened_at', '>=', now()->subDays(2))->get() as $o) {
            $out[$o->online_ref] = $this->stateOf($o);
        }

        return $out;
    }

    public function stateOf(Order $o): string
    {
        if ($o->status === 'voided') {
            return 'cancelled';
        }
        if ($o->status === 'closed' && ! DeliveryService::isDeliveryOrder($o)) {
            return 'completed';
        }
        {
            $s = DeliveryService::state($o);
            if ($s === 'cancelled') {
                return 'cancelled';
            }
            if (in_array($s, ['closed', 'delivered'], true)) {
                return 'completed';
            }
            if ($s === 'out') {
                return 'out';
            }
            if (in_array($s, ['packed', 'awaiting_dispatch'], true)) {
                return 'ready';
            }
        }
        $items = $o->items()->where('is_modifier', false)->where('is_comment', false)->whereNull('entry_source')->get();
        if ($items->isNotEmpty() && $items->every(fn ($i) => $i->ready_at || $i->served_at)) {
            return 'ready';
        }

        return $items->contains(fn ($i) => $i->sent_at) ? 'preparing' : 'accepted';
    }
}

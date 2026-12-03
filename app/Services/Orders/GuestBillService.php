<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\GuestBill;
use App\Models\Order;
use App\Models\OrderGuest;
use App\Models\OrderItem;
use App\Models\PrintJob;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Collection;

/**
 * Guest bills (Order Guide §3, §14, §20). A bill covers one guest or several. Once any bill is
 * active the order is frozen (no discounts, deletions or new items) until it is voided with F_CCB.
 * Bills for different guests add up to the order total to the cent: the bill that completes the order
 * takes whatever the earlier bills left, so rounding never leaves a stray cent.
 */
class GuestBillService
{
    public function __construct(private readonly TotalsService $totals) {}

    /**
     * @param  int[]|null  $guests  null = every guest not already billed
     * @return array{bill: GuestBill, order: Order, print_job: PrintJob}
     */
    public function print(Order $order, Staff $staff, ?array $guests, bool $isolate, OrderService $orders): array
    {
        if (! in_array($order->status, ['open', 'printed', 'guest_bill_printed'], true)) {
            throw new ApiException($order->status === 'held' ? 'This order is on hold. Resume it first.' : 'This order is no longer open.', 'ORDER_NOT_EDITABLE', 409);
        }

        $billed = $this->billedGuests($order);
        $withItems = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->pluck('guest_number')->map(fn ($g) => (int) $g)->unique()->values()->all();
        $remaining = array_values(array_diff($withItems, $billed));
        $guests = $guests === null ? $remaining : array_values(array_unique(array_map('intval', $guests)));

        if (! $guests) {
            throw new ApiException('There is nothing left to bill on this order.', 'NOTHING_TO_BILL', 422);
        }
        if (array_diff($guests, $withItems)) {
            throw new ApiException('A guest with no items cannot be billed.', 'NOTHING_TO_BILL', 422);
        }
        if (array_intersect($guests, $billed)) {
            throw new ApiException('A bill is already printed for one of those guests. Void it first (F_CCB).', 'GUEST_ALREADY_BILLED', 409);
        }

        // Printing one guest's bill from a shared order moves them to their own order, so checkout is against a clean order.
        if ($isolate && array_diff($remaining, $guests)) {
            $order->loadMissing('table');
            $mover = new OrderMover;
            $new = app(TransferService::class)->splitOff($order, $staff, $mover->headsOfGuests($order, $guests), $order->waiter_id, null, true);
            $order = $new;
            $guests = null;
            $billed = [];
            $remaining = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->pluck('guest_number')->map(fn ($g) => (int) $g)->unique()->values()->all();
            $guests = $remaining;
        }

        // Printing a bill still sends anything new to the kitchen, except quick service: those go when they are paid.
        if ($order->order_type !== 'quick_service' && OrderItem::where('order_id', $order->id)->where('status', OrderItem::NEW)->where('is_modifier', false)->exists()) {
            try {
                $orders->fire($order->load(['table:id,label', 'waiter:id,name']), $staff);
            } catch (ApiException $e) {
                if ($e->errorCode !== 'NOTHING_TO_SEND') {
                    throw $e;
                }
            }
        }

        ['amounts' => $amounts, 'tax_lines' => $taxLines] = $this->amounts($order, $guests, array_diff($remaining, $guests) === []);
        $bill = GuestBill::create([
            'order_id' => $order->id, 'guest_numbers' => array_values($guests), 'status' => 'active',
            'printed_by_staff_id' => $staff->id, 'printed_at' => now(), 'tax_lines' => $taxLines,
        ] + $amounts);
        $order->update(['status' => 'guest_bill_printed']);

        $lines = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->whereIn('guest_number', $guests)->orderBy('guest_number')->orderBy('id')->get();
        $job = PrintJob::create([
            'order_id' => $order->id, 'kind' => 'guest_bill', 'status' => 'pending', 'created_by_staff_id' => $staff->id,
            'payload' => [
                'order_id' => $order->id, 'bill_id' => $bill->id, 'guests' => array_values($guests), 'amounts' => $amounts, 'tax_lines' => $taxLines,
                'table' => $order->table_id ? 'Table '.(\App\Models\RestaurantTable::where('id', $order->table_id)->value('label') ?? '') : (string) ($order->tab_name ?: ''),
                'waiter' => (string) (\App\Models\Staff::where('id', $order->waiter_id)->value('name') ?? ''),
                'lines' => $lines->map(fn ($l) => ['qty' => (float) $l->qty, 'name' => $l->name, 'guest' => $l->guest_number])->all(),
            ],
        ]);

        app(\App\Services\Devices\PrintService::class)->attemptAfterCommit($job->id);

        AuditLogger::log(AuditEvents::GUEST_BILL_PRINTED, $order->id, ['bill_id' => $bill->id, 'guests' => array_values($guests), 'amount' => $amounts['total']], null, null, [
            'entity_type' => 'guest_bill', 'entity_id' => $bill->id,
        ]);

        return ['bill' => $bill, 'order' => $order, 'print_job' => $job];
    }

    public function void(Order $order, Staff $staff, ?string $reason, ?string $pin): void
    {
        $active = GuestBill::where('order_id', $order->id)->where('status', 'active')->get();
        if ($active->isEmpty()) {
            throw new ApiException('No guest bill is printed for this order.', 'NO_GUEST_BILL', 409);
        }
        $authBy = (new Authorization)->require($staff, ['F_CCB'], $pin, 'void a guest bill');
        if (! $reason || mb_strlen(trim($reason)) < 3) {
            throw new ApiException('A reason is required to void a guest bill.', 'REASON_REQUIRED', 422);
        }

        GuestBill::whereIn('id', $active->pluck('id'))->update([
            'status' => 'voided', 'voided_at' => now(), 'voided_by_staff_id' => $staff->id,
            'void_authorized_by_staff_id' => $authBy?->id, 'void_reason' => mb_substr(trim($reason), 0, 255),
        ]);
        $order->update(['status' => 'open']);

        AuditLogger::log(AuditEvents::GUEST_BILL_VOIDED, $order->id, ['bills' => $active->pluck('id')->all(), 'amount' => round($active->sum('total'), 2)], $authBy?->id, null, [
            'entity_type' => 'order', 'entity_id' => $order->id, 'reason' => $reason,
        ]);
    }

    /** Cents already paid (or being paid) against one bill. */
    public static function paidCents(GuestBill $b): int
    {
        return (int) round(((float) \App\Models\Payment::where('guest_bill_id', $b->id)->whereIn('status', [\App\Models\Payment::SUCCEEDED, \App\Models\Payment::PENDING])->sum('amount')) * 100);
    }

    /** @return list<int> guests covered by an active bill */
    public function billedGuests(Order $order): array
    {
        return GuestBill::where('order_id', $order->id)->where('status', 'active')->get()
            ->flatMap(fn ($b) => $b->guest_numbers)->map(fn ($g) => (int) $g)->unique()->values()->all();
    }

    /**
     * The amounts of one bill, and its tax and levy lines. Each tax is shared by the guests' taxable value (what is not exempt
     * from it), the last bill takes what the earlier ones left, so the bills add up to the order to the cent.
     *
     * @return array{amounts: array{subtotal:string, discount:string, surcharge:string, tax:string, total:string}, tax_lines: list<array<string,mixed>>}
     */
    private function amounts(Order $order, array $guests, bool $completes): array
    {
        $all = OrderItem::where('order_id', $order->id)->get();
        $rows = $order->discounts()->get();
        $whole = $this->totals->compute($all, 0.0, 0.0, $rows);
        $mine = $this->totals->compute($all->whereIn('guest_number', $guests)->values(), 0.0, 0.0, $rows, false);
        // Taxable value before any discount, so a cash discount cannot skew one guest's share.
        $wholeRaw = collect($this->totals->compute($all, 0.0, 0.0, collect(), false)['taxes'])->keyBy('code');
        $mineRaw = collect($this->totals->compute($all->whereIn('guest_number', $guests)->values(), 0.0, 0.0, collect(), false)['taxes'])->keyBy('code');

        $S = TotalsService::cents($whole['subtotal']);
        $s = TotalsService::cents($mine['subtotal']);
        $parts = ['subtotal' => $s];

        $previous = GuestBill::where('order_id', $order->id)->where('status', 'active')->get();
        $closing = $completes && $previous->isNotEmpty();
        foreach (['discount', 'surcharge'] as $k) {
            // Rounding in the guest's favour is a reduction like any other, so it is shared out inside "discount".
            $wholeC = TotalsService::cents($whole[$k]) + ($k === 'discount' ? TotalsService::cents($whole['rounding']) : 0);
            $parts[$k] = $closing ? $wholeC - (int) round($previous->sum($k) * 100) : ($S > 0 ? intdiv($wholeC * $s * 2 + $S, 2 * $S) : 0);   // proportional share, half-up
        }
        $taxLines = [];
        $taxCents = 0;
        $exclusive = 0;
        foreach ($whole['taxes'] as $t) {
            $W = (int) $t['amount_cents'];
            $Wt = (int) ($wholeRaw[$t['code']]['taxable_cents'] ?? 0);
            $mt = (int) ($mineRaw[$t['code']]['taxable_cents'] ?? 0);
            if ($closing) {
                $done = $previous->sum(fn ($b) => (int) (collect((array) $b->tax_lines)->firstWhere('code', $t['code'])['amount_cents'] ?? 0));
                $c = $W - $done;
            } else {
                $c = $Wt > 0 ? intdiv($W * $mt * 2 + $Wt, 2 * $Wt) : 0;
            }
            $taxCents += $c;
            $exclusive += $t['inclusive'] ? 0 : $c;
            $taxLines[] = ['code' => $t['code'], 'name' => $t['name'], 'kind' => $t['kind'], 'rate' => $t['rate'], 'inclusive' => $t['inclusive'],
                'taxable' => TotalsService::fmt($mt), 'amount' => TotalsService::fmt($c), 'amount_cents' => $c];
        }
        $parts['tax'] = $taxCents;
        if ($closing) {
            $parts['subtotal'] = $S - (int) round($previous->sum('subtotal') * 100);
        }
        $total = $parts['subtotal'] - $parts['discount'] + $parts['surcharge'] + $exclusive;

        return ['amounts' => array_map(fn ($c) => TotalsService::fmt($c), $parts + ['total' => $total]), 'tax_lines' => $taxLines];
    }

    /**
     * Splits the whole bill evenly into $parts guest bills, one per guest, for a table that ate and is paying together.
     * Every item is divided into $parts equal portions (the last takes any remainder, so nothing is lost), the portions go
     * to guests 1..$parts, and a bill is printed for each. The last bill takes whatever the earlier ones left, so the bills
     * add up to the order total to the cent. Needs ORDER_SPLIT, or a PIN from someone who holds it.
     *
     * @return list<GuestBill>
     */
    public function splitEvenly(Order $order, Staff $staff, int $parts, ?string $pin, OrderService $orders): array
    {
        $authBy = (new Authorization)->require($staff, ['ORDER_SPLIT'], $pin, 'split the bill');
        if ($parts < 2 || $parts > 20) {
            throw new ApiException('Split the bill between 2 and 20 ways.', 'SPLIT_BAD_DIVISOR', 422);
        }
        if (GuestBill::where('order_id', $order->id)->where('status', 'active')->exists()) {
            throw new ApiException('A bill is already printed. Void it (F_CCB) before splitting again.', 'GUEST_ALREADY_BILLED', 409);
        }
        if (! in_array($order->status, ['open', 'printed'], true)) {
            throw new ApiException($order->status === 'held' ? 'This order is on hold. Resume it first.' : 'This order cannot be split now.', 'ORDER_NOT_EDITABLE', 409);
        }
        if (OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->where('guest_number', '>', $parts)->exists()) {
            throw new ApiException('Some items belong to a guest beyond the number of bills. Move them first, or split into more.', 'SPLIT_GUEST_CONFLICT', 422);
        }
        $heads = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->orderBy('id')->get();
        if ($heads->isEmpty()) {
            throw new ApiException('There is nothing to split yet.', 'NOTHING_TO_BILL', 422);
        }
        while (OrderGuest::where('order_id', $order->id)->count() < $parts) {
            $orders->addGuest($order);
        }
        $targets = range(1, $parts);
        $splitter = app(ItemSplitter::class);
        foreach ($heads as $line) {
            try {
                $splitter->split($order, $line, 'guests', ['guests' => $targets]);
            } catch (ApiException $e) {
                throw new ApiException($line->name.': '.$e->getMessage(), $e->errorCode, $e->status);
            }
        }
        $bills = [];
        foreach ($targets as $g) {
            $bills[] = $this->print($order->refresh(), $staff, [$g], false, $orders)['bill'];
        }
        AuditLogger::log('bill_split_evenly', $order->id, ['parts' => $parts, 'bills' => array_map(fn ($b) => ['id' => $b->id, 'total' => $b->total], $bills)], $authBy?->id, $staff->id, ['entity_type' => 'order', 'entity_id' => $order->id]);

        return $bills;
    }
}

<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Payments\RefundService;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;

/**
 * Closed-order removal and return (Order Processing guide). F_DCO deletes a closed order outright; without it one of F_STRN, F_REP or F_DP has to be
 * confirmed by someone who holds it. Every payment is paid back (by the method when it can, else recorded as refunded manually), the order becomes
 * "voided" (so the Back Office takes the sale off the reports and puts the stock back) and the audit log keeps who, why and the comment.
 * A return does the same and then opens a fresh order carrying the same items, ready to change and take payment on again.
 */
class ClosedOrderService
{
    public const PERMS = ['F_DCO', 'F_STRN', 'F_REP', 'F_DP'];

    public function __construct(private readonly Authorization $auth, private readonly RefundService $refunds, private readonly OrderService $orders) {}

    public function delete(Order $order, Staff $staff, string $reason, string $comment, ?string $pin): void
    {
        $this->remove($order, $staff, $reason, $comment, $pin, AuditEvents::ORDER_CLOSED_DELETED);
    }

    /** @return Order the new order that holds the items */
    public function return(Order $order, Staff $staff, string $reason, string $comment, ?string $pin): Order
    {
        $order->load('items');
        $this->remove($order, $staff, $reason, $comment, $pin, AuditEvents::ORDER_RETURNED);
        $new = $order->order_type === 'table' && $order->table_id
            ? $this->orders->openTable($staff, (int) $order->table_id, max(1, (int) $order->guest_count))
            : $this->orders->openNamed($staff, $order->order_type, $order->tab_name, $order->customer_phone, max(1, (int) $order->guest_count));
        foreach ($order->items->where('is_modifier', false)->where('is_comment', false) as $line) {
            $mods = $order->items->where('parent_id', $line->id)->where('is_modifier', true)->filter(fn ($m) => $m->option_id)
                ->map(fn ($m) => ['option_id' => $m->option_id, 'qty' => (int) ($m->qty ?: 1), 'half' => (int) ($m->half ?? 0)])->values()->all();
            try {
                $this->orders->addItem($new, $staff, array_filter(['item_id' => $line->item_id, 'qty' => $line->qty, 'guest' => $line->guest_number, 'modifiers' => $mods ?: null, 'course_no' => $line->course_no ?? null]));
            } catch (ApiException $e) {
                // An item that is no longer on the menu is left out; the waiter sees the order without it.
            }
        }

        return $new;
    }

    private function remove(Order $order, Staff $staff, string $reason, string $comment, ?string $pin, string $event): void
    {
        if ($order->status !== 'closed') {
            throw new ApiException($order->status === 'voided' ? 'This order was already deleted.' : 'Only a closed order can be deleted or returned. Void an open order instead.', 'BAD_STATE', 409);
        }
        $by = $this->auth->requireAny($staff, self::PERMS, $pin, 'delete or return a closed order');
        $reason = trim($reason);
        $comment = trim($comment);
        if (mb_strlen($reason) < 3) {
            throw new ApiException('Choose the reason for deleting this order.', 'REASON_REQUIRED', 422);
        }
        if (mb_strlen($comment) < 3) {
            throw new ApiException('Enter a detailed comment.', 'COMMENT_REQUIRED', 422);
        }
        $paid = Payment::where('order_id', $order->id)->where('status', Payment::SUCCEEDED)->orderBy('id')->get();
        foreach ($paid as $p) {   // refuse before any money moves
            if (in_array($p->method, ['deposit', 'credit', 'house'], true) && TotalsService::cents($p->amount) - Refund::refundedCents($p->id) > 0) {
                throw new ApiException('Part of this order went to a deposit, company or house account. Correct that on the account first, then delete the order.', 'REFUND_NOT_SUPPORTED', 422);
            }
        }
        $why = mb_substr("$reason: $comment", 0, 240);
        $given = [];
        foreach ($paid as $p) {
            $left = TotalsService::cents($p->amount) - Refund::refundedCents($p->id);
            if ($left <= 0) {
                continue;
            }
            $amount = number_format($left / 100, 2, '.', '');
            try {
                $r = $this->refunds->refund($staff, $p, $amount, $why, false, null, null, $by ?? $staff);
            } catch (ApiException $e) {
                if ($e->errorCode !== 'REFUND_NOT_SUPPORTED') {
                    throw $e;
                }
                $r = $this->refunds->refund($staff, $p, $amount, $why, true, null, null, $by ?? $staff);
            }
            if ($r['refund']->status !== 'succeeded') {
                throw new ApiException('Could not pay '.($p->tender_label ?: $p->method).' back: '.$r['refund']->message.' Nothing else was changed; try again or refund that payment manually first.', 'REFUND_FAILED', 502);
            }
            $given[] = ['payment_id' => $p->id, 'amount' => $amount, 'refund_id' => $r['refund']->id];
        }
        DB::transaction(function () use ($order, $staff, $by, $why, $event, $reason, $comment, $given) {
            $before = $order->status;
            $order->update(['status' => 'voided', 'close_reason' => $why, 'closed_by_staff_id' => $staff->id]);
            AuditLogger::log($event, $order->id, ['reason' => $reason, 'comment' => $comment, 'refunded' => $given], $by?->id, $staff->id, [
                'entity_type' => 'order', 'entity_id' => $order->id, 'reason' => $why, 'before' => ['status' => $before], 'after' => ['status' => 'voided'],
            ]);
        });
        // One return receipt for the whole removal, naming who authorised it and why.
        try {
            app(\App\Services\Devices\PrintService::class)->queueReturnReceipt($order->refresh(), array_column($given, 'refund_id'), $staff->id, ['authorized_by_id' => $by?->id, 'reason' => $reason, 'comment' => $comment, 'mode' => $event === AuditEvents::ORDER_RETURNED ? 'return' : 'delete']);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Staff;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\TotalsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Open orders and Closed orders (Cash register menu). Everyone sees their own orders; whoever may work on
 * other waiters' orders, open reports, refund or manage sees everyone's. Read only: nothing here changes an order.
 */
class OrderListController extends Controller
{
    private const LIMIT = 200;

    public function __construct(private readonly TotalsService $totals, private readonly OrderPresenter $presenter) {}

    public function index(Request $request): JsonResponse
    {
        $in = $request->validate([
            'state' => ['required', 'in:open,closed'],
            'type' => ['nullable', 'in:table,tab,quick_service,take_out'],
            'waiter_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:60'],
            'cashier_id' => ['nullable', 'integer'],
            'pay' => ['nullable', 'in:unpaid,paid,refunded'],
            'method' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $me = $request->user();
        $all = $this->seesAll($me);
        $open = $in['state'] === 'open';
        if (! $open && ! $me->hasPermission('F_CLOR') && ! $me->isManager()) {
            return response()->json(['ok' => false, 'error' => 'You do not have permission to view closed orders (F_CLOR).', 'code' => 'FORBIDDEN'], 403);
        }

        $query = Order::query()->with(['waiter:id,name', 'table:id,label', 'closer:id,name']);
        if ($open) {
            $query->whereIn('status', Order::LIVE)->orderBy('opened_at');
        } else {
            // Closed today unless a period is asked for. Merged orders are history of the order they merged into.
            $from = Carbon::parse($in['from'] ?? now()->toDateString())->startOfDay();
            $to = Carbon::parse($in['to'] ?? $in['from'] ?? now()->toDateString())->endOfDay();
            $query->whereIn('status', ['closed', 'voided'])->whereNull('merged_into_order_id')->whereBetween('closed_at', [$from, $to])->orderByDesc('closed_at');
        }
        if (! $all) {
            $query->where('waiter_id', $me->id);
        } elseif (! empty($in['waiter_id'])) {
            $query->where('waiter_id', (int) $in['waiter_id']);
        }
        if (! empty($in['type'])) {
            $query->where('order_type', $in['type']);
        }
        if (! $open) {
            // Closed-order filters. Payment status here means: unpaid = closed with no successful payment, paid = at least one
            // successful payment, refunded = at least one refund against its payments.
            if (! empty($in['cashier_id'])) {
                $query->where('closed_by_staff_id', (int) $in['cashier_id']);
            }
            $paid = fn ($m = null) => Payment::query()->select('id')->whereColumn('payments.order_id', 'orders.id')->where('status', Payment::SUCCEEDED)
                ->when($m, fn ($x) => $x->where(fn ($y) => $y->where('method', $m)->orWhere('tender_label', $m)));
            if (($in['pay'] ?? null) === 'unpaid') {
                $query->where('status', 'closed')->whereNotExists($paid());
            } elseif (($in['pay'] ?? null) === 'paid') {
                $query->whereExists($paid());
            } elseif (($in['pay'] ?? null) === 'refunded') {
                $query->whereExists(fn ($x) => $x->from('refunds')->select('refunds.id')->join('payments as rp', 'rp.id', '=', 'refunds.payment_id')->whereColumn('rp.order_id', 'orders.id'));
            }
            if (! empty($in['method'])) {
                $query->whereExists($paid($in['method']));
            }
        }
        if (! empty($in['q'])) {
            $q = trim($in['q']);
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(function ($w) use ($q, $like) {
                if (ctype_digit($q)) {
                    $w->orWhere('id', (int) $q);
                }
                $w->orWhere('external_number', $q)->orWhere('tab_name', 'like', $like)->orWhere('customer_phone', 'like', $like)
                    ->orWhereHas('table', fn ($t) => $t->where('label', 'like', $like));
            });
        }

        $total = (clone $query)->count();
        $rows = $query->limit(self::LIMIT)->get()->map(fn (Order $o) => $this->row($o))->values();

        return response()->json([
            'ok' => true, 'state' => $in['state'], 'orders' => $rows, 'count' => $total, 'truncated' => $total > self::LIMIT,
            'sum' => TotalsService::fmt((int) $rows->sum(fn ($r) => TotalsService::cents($r['total']))),
            'scope' => $all ? 'all' : 'mine', 'currency' => (string) config('pos.currency', 'KES'),
            'can_refund' => $me->hasPermission('REFUND'),
            'waiters' => $all ? Staff::orderBy('name')->get(['id', 'name']) : [],
            'methods' => $all && ! $open ? Payment::query()->where('status', Payment::SUCCEEDED)->whereNotNull('tender_label')->distinct()->orderBy('tender_label')->pluck('tender_label')->values() : [],
        ]);
    }

    /** One order for the detail panel: items, totals and payments. */
    public function show(Request $request, Order $order): JsonResponse
    {
        abort_unless($this->seesAll($request->user()) || (int) $order->waiter_id === (int) $request->user()->id, 403, 'That order belongs to another employee.');
        $p = $this->presenter->present($order, $request->user());

        return response()->json(['ok' => true, 'order' => [
            'id' => $p['id'], 'status' => $p['status'], 'type' => $p['type'], 'table' => $p['table'], 'tab_name' => $p['tab_name'],
            'waiter' => $p['waiter'], 'guest_count' => $p['guest_count'], 'opened_at' => $p['opened_at'],
            'closed_at' => $order->closed_at?->toIso8601String(), 'close_reason' => $order->close_reason, 'fulfilment' => $order->fulfilment,
            'items' => collect($p['items'])->map(fn ($i) => [
                'name' => $i['name'], 'size' => $i['size'], 'qty' => $i['qty'], 'line_total' => $i['line_total'], 'guest' => $i['guest'],
                'modifiers' => collect($i['modifiers'])->pluck('label')->all(),
            ])->all(),
            'totals' => $p['totals'], 'payment' => $p['payment'], 'external_number' => $order->external_number,
            'customer' => $this->customerFor($request->user(), $order),
        ]]);
    }

    /** @return array<string, mixed> */
    private function row(Order $o): array
    {
        $o->load('items');
        $t = $this->totals->forOrder($o);
        $paid = Payment::paidCents($o->id);
        $refunded = (int) Payment::where('order_id', $o->id)->where('status', Payment::SUCCEEDED)->pluck('id')->sum(fn ($id) => Refund::refundedCents($id));
        $methods = Payment::where('order_id', $o->id)->where('status', Payment::SUCCEEDED)->pluck('tender_label')->unique()->values()->all();

        return [
            'id' => $o->id,
            'type' => $o->order_type,
            'where' => $o->table?->label ?? $o->tab_name ?? ($o->order_type === 'quick_service' ? 'Quick receipt' : ($o->customer_phone ?: 'Take out')),
            'status' => $o->status,
            'waiter' => $o->waiter?->name,
            'guests' => $o->guest_count,
            'lines' => $o->items->where('is_modifier', false)->where('is_comment', false)->count(),
            'opened_at' => $o->opened_at?->toIso8601String(),
            'closed_at' => $o->closed_at?->toIso8601String(),
            'closed_by' => $o->closer?->name,
            'close_reason' => $o->close_reason,
            'total' => $t['total'],
            'paid' => TotalsService::fmt($paid),
            'refunded' => TotalsService::fmt($refunded),
            'balance' => TotalsService::fmt(max(0, TotalsService::cents($t['total']) - $paid)),
            'methods' => $methods,
            'unpaid_close' => $o->status === 'closed' && $paid === 0 && TotalsService::cents($t['total']) > 0,
        ];
    }

    /** Who the order was for: the linked guest and, for a banquet, the banquet customer. Needs CLOSED_ORDER_CUSTOMER_VIEW on a closed order. @return array<string, mixed>|null */
    private function customerFor(Staff $viewer, Order $o): ?array
    {
        $closed = in_array($o->status, ['closed', 'voided'], true);
        if ($closed && ! $viewer->hasPermission('CLOSED_ORDER_CUSTOMER_VIEW')) {
            return ['hidden' => true];
        }
        $out = [];
        $cid = \Illuminate\Support\Facades\DB::table('order_customers')->where('order_id', $o->id)->value('customer_id');
        if ($cid) {
            $c = \App\Models\Customer::find($cid);
            $c && $out['guest'] = ['name' => $c->name, 'phone' => $c->phone, 'email' => $c->email, 'card_number' => $c->card_number, 'discount_percent' => $c->discount_percent];
        }
        $b = \App\Models\Reservation::where('order_id', $o->id)->where('kind', 'banquet')->first();
        $b && $out['banquet'] = ['customer' => $b->customer_name, 'phone' => $b->phone, 'starts_at' => $b->starts_at->toIso8601String(), 'guests' => (int) $b->guests];

        return $out ?: null;
    }

    private function seesAll(Staff $s): bool
    {
        return $s->isManager() || $s->hasPermission('F_AOT') || $s->hasPermission('REPORTS_VIEW') || $s->hasPermission('REFUND');
    }
}

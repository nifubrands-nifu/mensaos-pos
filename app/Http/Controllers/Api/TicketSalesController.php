<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Sync\BoTickets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Selling event tickets and taking vouchers at the till (PAYMENT_TAKE). The Back Office does the work; this passes it on and keeps an audit line. */
class TicketSalesController extends Controller
{
    public function __construct(private readonly BoTickets $bo) {}

    public function events(): JsonResponse
    {
        return response()->json(['ok' => true] + $this->bo->events())->header('Cache-Control', 'no-store');
    }

    public function sell(Request $r): JsonResponse
    {
        $in = $r->validate([
            'event_id' => ['required', 'integer'], 'qty' => ['required', 'array'], 'qty.*' => ['integer', 'min:0', 'max:50'],
            'buyer_name' => ['nullable', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:120'],
            'method' => ['required', 'in:cash,mpesa,card,bank'], 'pos_ref' => ['nullable', 'string', 'max:40'],
        ]);
        $shift = app(\App\Services\Till\TillService::class)->ensure($r->user()->id);   // no ticket sale without an open till shift
        $key = (string) ($r->header('Idempotency-Key') ?: uniqid('tk', true));
        $res = $this->bo->sell($in, $key);
        $num = (string) ($res['order']['number'] ?? '');
        if ($num !== '' && ! \Illuminate\Support\Facades\DB::table('shift_ticket_sales')->where('order_number', $num)->exists()) {
            \Illuminate\Support\Facades\DB::table('shift_ticket_sales')->insert(['shift_id' => $shift->id, 'staff_id' => $r->user()->id, 'order_number' => $num, 'event_name' => mb_substr((string) ($res['event']['name'] ?? ''), 0, 160),
                'method' => $in['method'], 'tickets' => count($res['codes'] ?? []), 'amount' => ((int) ($res['order']['total_cents'] ?? 0)) / 100, 'created_at' => now(), 'updated_at' => now()]);
        }
        AuditLogger::log('ticket_sold', null, ['order' => $res['order']['number'] ?? null, 'event' => $in['event_id'], 'method' => $in['method'], 'total_cents' => $res['order']['total_cents'] ?? null], null, $r->user()->id);

        return response()->json(['ok' => true] + $res);
    }

    public function voucher(string $code): JsonResponse
    {
        return response()->json(['ok' => true] + $this->bo->voucher($code));
    }

    public function redeem(Request $r): JsonResponse
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:40'], 'cents' => ['required', 'integer', 'min:1'], 'ref' => ['required', 'string', 'max:60']]);
        $res = $this->bo->redeem($in['code'], $in['cents'], $in['ref']);
        AuditLogger::log('ticket_voucher_redeemed', null, ['code' => $in['code'], 'cents' => $in['cents'], 'ref' => $in['ref']], null, $r->user()->id);

        return response()->json(['ok' => true] + $res);
    }
}

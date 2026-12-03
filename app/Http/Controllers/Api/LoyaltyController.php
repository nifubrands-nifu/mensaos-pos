<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderLoyalty;
use App\Services\Loyalty\LoyaltyDesk;
use App\Services\Orders\OrderPresenter;
use App\Services\Orders\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Loyalty button on the order screen. */
class LoyaltyController extends Controller
{
    public function __construct(private readonly OrderService $orders, private readonly OrderPresenter $presenter, private readonly LoyaltyDesk $desk) {}

    /** The code is one-time, so identifying is not replayed by the order command queue. It also saves the guest on the order and applies their offers when the plugin is set to. */
    public function identify(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['token' => ['required', 'string', 'max:40'], 'revision' => ['required', 'integer', 'min:1']]);
        $card = $this->desk->identify($order, $request->user(), $in['token']);
        $auto = (bool) (LoyaltyDesk::plugin()?->config()['auto_apply'] ?? true);

        return $this->respond($request, $order, (int) $in['revision'], $auto ? fn (Order $o) => $this->desk->apply($o, $request->user()) : fn () => null, ['guest' => $card, 'auto' => $auto]);
    }

    public function apply(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->respond($request, $order, (int) $in['revision'], fn (Order $o) => $this->desk->apply($o, $request->user()));
    }

    /** Combos need no guest: the till asks the Back Office which automatic combos this order qualifies for. */
    public function combos(Request $request, Order $order): JsonResponse
    {
        return $this->apply($request, $order);
    }

    /** The cashier types the guest's phone (with the guest's agreement) so the e-receipt goes by WhatsApp or SMS when the order closes. */
    public function receipt(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'phone' => ['required', 'string', 'max:25'], 'channel' => ['required', 'in:whatsapp,sms']]);

        return $this->respond($request, $order, (int) $in['revision'], fn (Order $o) => $this->desk->receipt($o, $in['phone'], $in['channel']));
    }

    /** Money paid in at the till goes into the guest's wallet. The key makes a retry harmless. */
    public function topup(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'program' => ['required', 'string', 'max:30'], 'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000']]);
        $key = 'POS'.$order->id.'-'.substr(hash('sha256', (string) ($request->header('Idempotency-Key') ?: uniqid('', true))), 0, 24);
        $out = [];
        $resp = $this->respond($request, $order, (int) $in['revision'], function (Order $o) use ($in, $key, &$out) {
            $out = $this->desk->topUp($o, $in['program'], (int) round(((float) $in['amount']) * 100), $key);
        }, []);
        $data = $resp->getData(true);
        $data['topup'] = $out;

        return response()->json($data);
    }

    public function giftCard(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'number' => ['required', 'string', 'max:30'], 'pin' => ['nullable', 'string', 'max:8']]);

        return $this->respond($request, $order, (int) $in['revision'], fn (Order $o) => $this->desk->giftCard($o, $request->user(), $in['number'], $in['pin'] ?? null));
    }

    public function customDiscount(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'percent' => ['required', 'numeric', 'gt:0', 'max:100'], 'reason' => ['required', 'string', 'min:3', 'max:100']]);

        return $this->respond($request, $order, (int) $in['revision'], fn (Order $o) => $this->desk->customDiscount($o, $request->user(), (float) $in['percent'], $in['reason']));
    }

    public function remove(Request $request, Order $order): JsonResponse
    {
        $in = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return $this->respond($request, $order, (int) $in['revision'], fn (Order $o) => $this->desk->remove($o));
    }

    /** @param array<string, mixed> $extra */
    private function respond(Request $request, Order $order, int $revision, \Closure $change, array $extra = []): JsonResponse
    {
        $updated = $this->orders->mutate($order->id, $revision, $request->user(), $change, false);
        $ol = OrderLoyalty::where('order_id', $order->id)->first();

        return response()->json(['ok' => true, 'order' => $this->presenter->present($updated, $request->user()),
            'loyalty' => $ol ? ['guest' => $ol->guest_name, 'combos' => $ol->combos ?? [], 'receipt_phone' => $ol->receipt_phone, 'points' => $ol->points, 'tier' => $ol->tier, 'offers' => $ol->applied ?? [], 'gifts' => $ol->notes['gifts'] ?? [], 'messages' => $ol->notes['messages'] ?? [], 'bonus_points' => $ol->notes['bonus_points'] ?? 0, 'custom_allowance' => (float) ($ol->notes['custom_discount_percent'] ?? 0), 'surcharge_cents' => (int) ($ol->notes['surcharge_cents'] ?? 0), 'gift_card_series' => $ol->notes['gift_card_series'] ?? null, 'gift_card_last4' => $ol->notes['gift_card_last4'] ?? null] : null] + $extra);
    }
}

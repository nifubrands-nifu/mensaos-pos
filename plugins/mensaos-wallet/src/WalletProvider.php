<?php

namespace Plugins\MensaosWallet;

use App\Models\OrderLoyalty;
use App\Models\Payment;
use App\Models\WalletCache;
use App\Plugins\AbstractPaymentProvider;
use App\Plugins\Contracts\SupportsRefunds;
use App\Plugins\Payments\PaymentRequest;
use App\Plugins\Payments\PaymentResult;
use App\Services\Hub\Replica;
use App\Services\Loyalty\WalletDesk;
use App\Services\Sync\Journal;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** The Back Office holds the money and decides. This class asks it, and only when it cannot be reached does the till decide from what it remembered. */
class WalletProvider extends AbstractPaymentProvider implements SupportsRefunds
{
    public function tender(): array
    {
        return [
            'label' => 'Guest wallet', 'method' => 'wallet', 'async' => false,
            'fields' => [
                ['key' => 'guest_number', 'label' => 'Guest number', 'type' => 'text', 'required' => false, 'placeholder' => 'Leave empty if the guest was identified on the order'],
                ['key' => 'offline_code', 'label' => 'Offline code', 'type' => 'text', 'required' => false, 'placeholder' => 'Only when there is no connection'],
            ],
        ];
    }

    private function bo(): ?PendingRequest
    {
        $url = rtrim((string) config('pos.sync.url'), '/');
        if ($url === '' || (string) config('pos.sync.token') === '') {
            return null;
        }

        return Http::baseUrl($url.'/api/v1/sync')->withToken((string) config('pos.sync.token'))->withHeaders(['X-Primary-Epoch' => (string) Replica::epoch()])->acceptJson()->timeout(8)->connectTimeout(4);
    }

    public function charge(PaymentRequest $request): PaymentResult
    {
        $program = trim((string) $this->cfg('program', ''));
        if ($program === '') {
            return PaymentResult::failed('The wallet program is not set. Ask a manager to finish setting up this payment method.');
        }
        $cents = (int) round(((float) $request->amount) * 100);
        $identified = OrderLoyalty::where('order_id', $request->orderId)->value('guest_ref');
        $typed = trim((string) $request->field('guest_number', ''));
        $code = trim((string) $request->field('offline_code', ''));
        $ref = $identified ?: $typed;
        if ($ref === '') {
            return PaymentResult::failed('Identify the guest with their QR code first, or type their guest number and the code from their app.');
        }
        $cache = WalletCache::where('guest_ref', $ref)->where('program', $program)->first();
        // A typed number proves nothing, so without the QR the guest must also read out the code from their phone.
        if (! $identified && (! $cache || ! $cache->secret || \App\Services\Loyalty\OfflinePass::verify((string) $cache->secret, $code) === null)) {
            return PaymentResult::failed('Identify the guest with their QR code, or enter the current code from the Wallet tab of their app.');
        }

        $bo = $this->bo();
        if ($bo) {
            try {
                $r = $bo->post('wallet/pay', ['ref' => $ref, 'program' => $program, 'amount_cents' => $cents, 'order_ref' => 'POS-'.$request->orderId, 'edge_id' => $request->merchantRef, 'order_cents' => $cents]);
                $j = $r->json();
                if ($r->successful() && is_array($j) && ! empty($j['ok'])) {
                    $cache && $cache->update(['balance_cents' => (int) ($j['balance_cents'] ?? max(0, $cache->balance_cents - $cents)), 'cached_at' => now()]);

                    return PaymentResult::succeeded($request->merchantRef, 'Paid from the guest wallet.', ['guest' => $ref, 'program' => $program]);
                }
                if ($r->status() >= 400 && $r->status() < 500 && is_array($j) && isset($j['error'])) {
                    return PaymentResult::failed((string) $j['error']);   // refused for a reason: do not fall back to offline
                }
            } catch (\Throwable) {
                // not reachable: fall through to the offline rules. The same merchantRef is the edge id, so if the Back Office did book it the later sync is a no-op.
            }
        }

        return $this->offline($request, $cache, $ref, $program, $cents, $code);
    }

    private function offline(PaymentRequest $request, ?WalletCache $cache, string $ref, string $program, int $cents, string $code): PaymentResult
    {
        if (! $cache) {
            return PaymentResult::failed('The Back Office cannot be reached and this till does not know this guest\'s wallet. Use another way to pay.');
        }
        $d = WalletDesk::allowOffline($cache, $cents, $code, $request->orderId);
        if (! $d['ok']) {
            return PaymentResult::failed('No connection to the Back Office. '.$d['message']);
        }
        Journal::record('wallet.debit', 'wallet.debit:'.$request->merchantRef, now(), ['edge_id' => $request->merchantRef, 'order_id' => 'POS-'.$request->orderId, 'ref' => $ref, 'program' => $program,
            'amount_cents' => $cents, 'offline_since' => ($cache->cached_at ?? now())->toIso8601String()]);
        $cache->update(['offline_spent_cents' => $cache->offline_spent_cents + $cents, 'last_window' => $d['window'], 'last_order_id' => $request->orderId]);

        return PaymentResult::succeeded($request->merchantRef, 'Paid from the wallet while offline. It will be booked when the connection returns.', ['guest' => $ref, 'program' => $program, 'offline' => true]);
    }

    public function status(Payment $payment): PaymentResult
    {
        return $payment->status === Payment::SUCCEEDED ? PaymentResult::succeeded($payment->reference, 'Paid from the guest wallet.') : PaymentResult::failed('Wallet payments finish at once; this one did not.');
    }

    /** Puts the money back in the wallet. Needs the Back Office: an offline payment that has not synced yet cannot be refunded until it has. */
    public function refund(Payment $payment, string $amount, string $reason): PaymentResult
    {
        $full = abs((int) round(((float) $amount) * 100)) >= (int) round(((float) $payment->amount) * 100);
        if (! $full) {
            return PaymentResult::failed('A wallet payment can only be refunded in full.');
        }
        $bo = $this->bo();
        if (! $bo) {
            return PaymentResult::failed('The till is not linked to the Back Office, so the wallet cannot be refunded.');
        }
        try {
            $r = $bo->post('wallet/reverse', ['edge_id' => (string) $payment->merchant_ref]);
            $j = $r->json();
            if ($r->successful() && is_array($j) && ! empty($j['ok'])) {
                return PaymentResult::succeeded(null, 'Returned to the guest wallet.');
            }

            return PaymentResult::failed(is_array($j) && isset($j['error']) ? (string) $j['error'] : 'The Back Office did not accept the refund. If this was paid offline, wait until the till has synced and try again.');
        } catch (\Throwable) {
            return PaymentResult::failed('The Back Office could not be reached. Try the refund again when the connection is back.');
        }
    }

    public function test(): array
    {
        $bo = $this->bo();
        if (! $bo) {
            return ['ok' => false, 'message' => 'This till is not linked to the Back Office.'];
        }
        try {
            return $bo->get('customers', ['have' => 'x'])->successful() ? ['ok' => true, 'message' => 'The Back Office answered.'] : ['ok' => false, 'message' => 'The Back Office answered with an error.'];
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'The Back Office could not be reached.'];
        }
    }
}

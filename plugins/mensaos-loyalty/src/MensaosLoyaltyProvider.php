<?php

namespace Plugins\MensaosLoyalty;

use App\Exceptions\ApiException;
use App\Plugins\AbstractLoyaltyProvider;
use App\Services\Hub\Replica;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Talks to this business's Back Office with the till's own sync token. The Back Office decides everything; this class only carries the question and the answer. */
class MensaosLoyaltyProvider extends AbstractLoyaltyProvider
{
    private function bo(): PendingRequest
    {
        $url = rtrim((string) config('pos.sync.url'), '/');
        if ($url === '' || (string) config('pos.sync.token') === '') {
            throw new ApiException('This till is not linked to the Back Office, so loyalty is not available.', 'LOYALTY_UNLINKED', 503);
        }

        return Http::baseUrl($url.'/api/v1/sync')->withToken((string) config('pos.sync.token'))->withHeaders(['X-Primary-Epoch' => (string) Replica::epoch()])->acceptJson()->timeout(8)->connectTimeout(4);
    }

    /** @return array<string, mixed> */
    private function post(string $path, array $body): array
    {
        try {
            $r = $this->bo()->post($path, $body);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ApiException('Loyalty needs a connection to the Back Office and it could not be reached. Try again, or carry on without loyalty.', 'LOYALTY_OFFLINE', 503);
        }
        $j = $r->json();
        if (! $r->successful() || ! is_array($j) || empty($j['ok'])) {
            $msg = is_array($j) && ! empty($j['error']) ? (string) $j['error'] : 'The Back Office did not accept the loyalty request.';
            $status = in_array($r->status(), [404, 409, 410, 422, 403], true) ? 422 : 502;
            throw new ApiException($msg, is_array($j) && ! empty($j['code']) ? (string) $j['code'] : 'LOYALTY_REFUSED', $status);
        }

        return $j;
    }

    public function identify(string $token, string $orderRef): array
    {
        $j = $this->post('loyalty/identify', ['token' => trim($token), 'order_ref' => $orderRef]);

        return (array) $j['guest'];
    }

    public function quote(?string $guestRef, array $order): array
    {
        $j = $this->post('loyalty/quote', ($guestRef ? ['ref' => $guestRef] : []) + $order);

        return ['offers' => (array) ($j['offers'] ?? []), 'discount_cents' => (int) ($j['discount_cents'] ?? 0), 'surcharge_cents' => (int) ($j['surcharge_cents'] ?? 0), 'custom_discount_percent' => (float) ($j['custom_discount_percent'] ?? 0), 'bonus_points' => (int) ($j['bonus_points'] ?? 0), 'gifts' => (array) ($j['gifts'] ?? []), 'messages' => (array) ($j['messages'] ?? []), 'combos' => (array) ($j['combos'] ?? [])];
    }

    public function giftCard(string $number, ?string $pin): array
    {
        $num = preg_replace('/[^0-9\-]/', '', $number) ?? '';
        $num !== '' || throw new ApiException('Enter the gift card number.', 'BAD_NUMBER', 422);
        try {
            $r = $this->bo()->get('gift-cards/'.$num, $pin !== null && $pin !== '' ? ['pin' => $pin] : []);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ApiException('The gift card could not be checked: the Back Office could not be reached.', 'LOYALTY_OFFLINE', 503);
        }
        $j = $r->json();
        if (! $r->successful() || ! is_array($j) || empty($j['ok'])) {
            throw new ApiException(is_array($j) && ! empty($j['error']) ? (string) $j['error'] : 'That gift card was not found.', 'GIFTCARD_REFUSED', 422);
        }

        return ['status' => (string) ($j['status'] ?? ''), 'series' => isset($j['series']) ? strtoupper((string) $j['series']) : null, 'balance_cents' => (int) ($j['balance_cents'] ?? 0)];
    }

    public function topUp(string $guestRef, string $program, int $cents, string $key): array
    {
        $j = $this->post('wallet/topup', ['ref' => $guestRef, 'program' => $program, 'amount_cents' => $cents, 'edge_id' => $key]);

        return ['balance_cents' => (int) ($j['balance_cents'] ?? 0), 'bonus_cents' => (int) ($j['bonus_cents'] ?? 0)];
    }

    public function test(): array
    {
        try {
            $r = $this->bo()->get('customers', ['have' => 'x']);

            return $r->successful() ? ['ok' => true, 'message' => 'The Back Office answered.'] : ['ok' => false, 'message' => 'The Back Office answered with an error ('.$r->status().').'];
        } catch (ApiException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'The Back Office could not be reached.'];
        }
    }
}

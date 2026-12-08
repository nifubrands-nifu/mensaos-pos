<?php

namespace App\Services\Sync;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Http;

/**
 * Event tickets sold and checked at the till. The Back Office owns events, ticket types, stock and the ticket PDF (sent on WhatsApp);
 * the till asks it live, so a seat is never sold twice. Needs the connection: offline the screen says so.
 */
class BoTickets
{
    private function http()
    {
        return Http::baseUrl(rtrim((string) config('pos.sync.url'), '/').'/api/v1/sync')->withToken((string) config('pos.sync.token'))
            ->acceptJson()->timeout((int) config('pos.sync.timeout', 10));
    }

    private function call(string $method, string $path, array $body = []): array
    {
        if (! config('pos.sync.url') || ! config('pos.sync.token')) {
            throw new ApiException('This till is not connected to the Back Office yet.', 'NOT_CONNECTED', 409);
        }
        try {
            $res = $method === 'GET' ? $this->http()->get($path) : $this->http()->post($path, $body);
        } catch (\Throwable) {
            throw new ApiException('The Back Office cannot be reached right now. Ticket sales need the connection.', 'OFFLINE', 503);
        }
        if (! $res->successful()) {
            throw new ApiException((string) ($res->json('error') ?: 'The Back Office refused that.'), (string) ($res->json('code') ?: 'REFUSED'), $res->status() >= 500 ? 502 : ($res->status() ?: 422));
        }

        return (array) $res->json();
    }

    public function events(): array
    {
        return $this->call('GET', 'tickets');
    }

    public function sell(array $in, string $key): array
    {
        return $this->call('POST', 'tickets/sell', $in + ['key' => $key]);
    }

    public function voucher(string $code): array
    {
        return $this->call('GET', 'tickets/voucher/'.rawurlencode($code));
    }

    public function redeem(string $code, int $cents, string $ref): array
    {
        return $this->call('POST', 'tickets/voucher/redeem', ['code' => $code, 'cents' => $cents, 'ref' => $ref]);
    }

    /** Cancels a voucher for good (its remaining value too). */
    public function voidVoucher(string $code, string $reason): array
    {
        return $this->call('POST', 'tickets/voucher/void', ['code' => $code, 'reason' => $reason]);
    }

    /** @param list<string> $numbers @return array<string, string> order number => status (paid, refunded...) */
    public function orderStatuses(array $numbers): array
    {
        return (array) ($this->call('GET', 'tickets/orders?numbers='.rawurlencode(implode(',', $numbers)))['orders'] ?? []);
    }

    /** A loyalty member: points, what a point is worth (cents), the smallest redemption. */
    public function member(string $ref): array
    {
        return $this->call('GET', 'loyalty/'.rawurlencode($ref));
    }

    public function redeemPoints(string $ref, int $points, string $orderRef, string $key): array
    {
        return $this->call('POST', 'loyalty/redeem', ['ref' => $ref, 'points' => $points, 'order_ref' => $orderRef, 'key' => $key]);
    }

    public function reversePoints(string $key, string $reason): array
    {
        return $this->call('POST', 'loyalty/reverse', ['key' => $key, 'reason' => $reason]);
    }
}

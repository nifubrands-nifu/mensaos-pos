<?php

namespace App\Services\Sync;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The till's line to the Back Office about M-Pesa money. Safaricom can only call a public address, so the Back Office receives every callback and
 * the till asks it whether a bill's money has arrived. Without a Back Office connection none of this is available and the till says so.
 */
final class BackOfficeMpesa
{
    public static function enabled(): bool
    {
        return Journal::enabled() && ! SyncState::get('fenced', false);
    }

    private static function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('pos.sync.url'), '/').'/api/v1/mpesa')->withToken((string) config('pos.sync.token'))
            ->withHeaders(['X-Primary-Epoch' => (string) \App\Services\Hub\Replica::epoch()])->acceptJson()->timeout(8);
    }

    /** @return array<string, mixed>|null null when the Back Office cannot be reached */
    public static function relay(): ?array
    {
        if (! self::enabled()) {
            return null;
        }
        $hit = Cache::get('bo-mpesa-relay');
        if (is_array($hit)) {
            return $hit;
        }
        try {
            $r = self::http()->get('relay');
        } catch (\Throwable) {
            return null;
        }
        if (! $r->successful() || ! $r->json('ok')) {
            return null;
        }
        $out = $r->json();
        Cache::put('bo-mpesa-relay', $out, 600);

        return $out;
    }

    /** @return array<string, mixed>|null the STK result for this checkout id, or null when nothing has arrived. Throws when the Back Office cannot be asked. */
    public static function stk(string $checkoutRequestId): ?array
    {
        return self::get(['checkout' => $checkoutRequestId])['transaction'] ?? null;
    }

    /** @return list<array<string, mixed>> unclaimed C2B money paid to this account number */
    public static function byRef(string $ref): array
    {
        return self::get(['ref' => $ref])['transactions'] ?? [];
    }

    /** @return list<array<string, mixed>> unclaimed C2B money of exactly this amount (cents) that arrived since a time, with no account number or this one */
    public static function byAmount(int $amountCents, \DateTimeInterface $since, string $ref = ''): array
    {
        return self::get(['amount_cents' => $amountCents, 'since' => $since->format('c'), 'ref' => $ref])['transactions'] ?? [];
    }

    /** A dynamic M-Pesa QR for one payment (base64 PNG). Throws with the Back Office's reason. @return array{image: string, ref: string} */
    public static function qr(int $amountCents, string $ref): array
    {
        $r = self::http()->timeout(25)->post('qr', ['amount_cents' => $amountCents, 'ref' => $ref]);
        if (! $r->successful() || ! $r->json('image')) {
            throw new \RuntimeException((string) ($r->json('error') ?: $r->json('message') ?: 'The Back Office could not make a QR code.'));
        }

        return ['image' => (string) $r->json('image'), 'ref' => (string) $r->json('ref')];
    }

    /** @return array<string, mixed>|null */
    public static function byCode(string $code): ?array
    {
        return self::get(['code' => $code])['transaction'] ?? null;
    }

    /** @return array<string, mixed> */
    public static function claim(string $transId, string $orderRef): array
    {
        $r = self::http()->post('claim', ['trans_id' => $transId, 'order_ref' => $orderRef]);
        if (! $r->successful()) {
            throw new \RuntimeException((string) ($r->json('error') ?: 'The Back Office refused the claim.'), $r->status());
        }

        return (array) $r->json('transaction');
    }

    /** @return array<string, mixed> */
    private static function get(array $q): array
    {
        $r = self::http()->get('lookup', $q);
        if (! $r->successful()) {
            throw new \RuntimeException('The Back Office could not be asked ('.$r->status().').');
        }

        return (array) $r->json();
    }
}

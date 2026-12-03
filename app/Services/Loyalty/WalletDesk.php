<?php

namespace App\Services\Loyalty;

use App\Models\WalletCache;
use Illuminate\Support\Facades\DB;

/** The till's memory of guest wallets, kept only so a wallet payment can be taken offline within the rules the Back Office set. */
class WalletDesk
{
    /** Called whenever the Back Office tells us about a guest. @param list<array<string, mixed>> $wallets */
    public static function remember(string $guestRef, array $wallets): void
    {
        foreach ($wallets as $w) {
            $program = (string) ($w['program'] ?? '');
            if ($program === '') {
                continue;
            }
            $off = (array) ($w['offline'] ?? []);
            $pending = (int) self::pendingDebits($guestRef, $program);   // spent here offline and not yet booked by the Back Office
            $row = WalletCache::firstOrNew(['guest_ref' => $guestRef, 'program' => $program]);
            $row->fill(['name' => $w['name'] ?? $program, 'currency' => $w['currency'] ?? null, 'balance_cents' => (int) ($w['balance_cents'] ?? 0), 'mode' => (string) ($off['mode'] ?? 'none'),
                'max_cents' => isset($off['max_cents']) ? (int) $off['max_cents'] : null, 'grace_hours' => (int) ($off['grace_hours'] ?? 0), 'cached_at' => now(), 'offline_spent_cents' => $pending]);
            if (! empty($off['secret'])) {
                $row->secret = (string) $off['secret'];
            } elseif (($off['mode'] ?? 'none') === 'none') {
                $row->secret = null;
            }
            $row->save();
        }
    }

    public static function pendingDebits(string $guestRef, string $program): int
    {
        $sum = 0;
        foreach (DB::table('sync_outbox')->where('type', 'wallet.debit')->whereNull('sent_at')->get(['payload']) as $e) {
            $p = json_decode((string) $e->payload, true);
            if (is_array($p) && ($p['ref'] ?? null) === $guestRef && ($p['program'] ?? null) === $program) {
                $sum += (int) ($p['amount_cents'] ?? 0);
            }
        }

        return $sum;
    }

    /**
     * Decides whether an offline payment may go ahead. The guest must prove they are there with the code from their phone.
     *
     * @return array{ok: bool, message: string, window?: int}
     */
    public static function allowOffline(WalletCache $c, int $cents, string $code, int $orderId): array
    {
        if ($c->mode === 'none' || ! $c->secret) {
            return ['ok' => false, 'message' => 'This wallet cannot be used without a connection.'];
        }
        if (! $c->cached_at || $c->cached_at->lt(now()->subHours(max(1, (int) $c->grace_hours)))) {
            return ['ok' => false, 'message' => 'This till has not seen this guest online recently enough to trust their balance. Try again once the connection is back.'];
        }
        $window = OfflinePass::verify((string) $c->secret, $code);
        if ($window === null) {
            return ['ok' => false, 'message' => 'That code is not right or has run out. Ask the guest to open the Wallet tab and read the current code.'];
        }
        if ($window <= (int) $c->last_window && (int) $c->last_order_id !== $orderId) {
            return ['ok' => false, 'message' => 'That code was already used. Wait for the guest\'s code to change and try again.'];
        }
        $left = (int) $c->balance_cents - (int) $c->offline_spent_cents;
        $limit = match ($c->mode) {
            'cached' => $left,
            'fixed' => $left + (int) ($c->max_cents ?? 0),
            default => PHP_INT_MAX,
        };
        if ($cents > $limit) {
            return ['ok' => false, 'message' => 'Not enough in the wallet to pay this without a connection. Known balance '.number_format(max(0, $left) / 100, 2).'.'];
        }

        return ['ok' => true, 'message' => 'ok', 'window' => $window];
    }
}

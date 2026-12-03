<?php

namespace App\Plugins\Contracts;

/**
 * A plugin that tells the till who a guest is and what loyalty rewards an order earns them. The POS never keeps balances or rules: it asks.
 *
 * identify() turns the one-time code the guest shows (a QR in their app, read by a scanner) into a small guest card. It spends the code.
 * quote() has no side effects: it returns what the guest's offers would give on this order. Both need a connection; neither is retried blindly.
 */
interface LoyaltyProvider
{
    /**
     * @return array{ref: string, name: string, points: int, worth_cents: int, tier: ?string, status: string}
     *
     * @throws \App\Exceptions\ApiException with a message the cashier can read
     */
    public function identify(string $token, string $orderRef): array;

    /**
     * @param  array{order_type: ?string, total_cents: int, lines: list<array{sku: ?string, category: ?string, qty: float}>}  $order
     * @return array{offers: list<array<string, mixed>>, discount_cents: int, bonus_points: int, gifts: list<string>, messages: list<string>}
     *
     * @throws \App\Exceptions\ApiException
     */
    public function quote(?string $guestRef, array $order): array;

    /** Credits the guest's wallet with money paid in at the till. @return array{balance_cents: int, bonus_cents: int} @throws \App\Exceptions\ApiException */
    public function topUp(string $guestRef, string $program, int $cents, string $key): array;

    /** Looks up a gift card by number: its series, status and balance. Nothing is spent. @return array{status: string, series: ?string, balance_cents: int} @throws \App\Exceptions\ApiException */
    public function giftCard(string $number, ?string $pin): array;

    /** @return array{ok: bool, message: string} */
    public function test(): array;

    /** @param array<string, mixed> $input @return array{ok: bool, message: string, config?: array<string, mixed>} */
    public function action(string $id, array $input = []): array;
}

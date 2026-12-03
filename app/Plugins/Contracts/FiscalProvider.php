<?php

namespace App\Plugins\Contracts;

/**
 * A fiscal plugin (for example Kenya's eTIMS) reports completed sales to a tax authority.
 *
 * Rules: never claim success without the authority's confirmation; say whether a failure is worth retrying
 * ('retry' => true for a network problem or a busy service, false for a rejected receipt that needs a person).
 * The core keeps a ledger row per sale, so a failed submission never blocks a sale or is silently lost.
 */
interface FiscalProvider
{
    /**
     * @param  array<string, mixed>  $receipt  normalised sale: reference, order_id, closed_at, currency, total, tax_total, lines[], payments[].
     *                                       A refund arrives as the same shape with type = 'credit_note', plus original_reference (the authority's number for the sale, when known), issued_at, reason and full_refund.
     *                                       Plugins that cannot issue credit notes must refuse them (ok = false), never report them as sales.
     * @return array{ok: bool, message: string, retry?: bool, reference?: string, meta?: array<string, mixed>}
     */
    public function submit(array $receipt): array;

    /** @return array{ok: bool, message: string} */
    public function test(): array;

    /** @param array<string, mixed> $input @return array{ok: bool, message: string, config?: array<string, mixed>} */
    public function action(string $id, array $input = []): array;
}

<?php

namespace App\Services\Orders;

use App\Models\Discount;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Collection;

/**
 * The only place subtotal, modifiers, discounts, surcharges, tax and rounding
 * are computed. Everything the browser shows is a preview of this.
 *
 * Money is integer cents internally with half-up rounding at each step, so
 * the figures can never drift by a cent between screens, receipts and reports.
 *
 * Order of operations (Order Guide §20):
 *  1. lines (modifiers included)            -> subtotal
 *  2. line-level adjustments, then flyers   -> "item level"
 *  3. order-level percentage discounts      (stacked percentages add, capped at 100)
 *  4. order-level cash discounts            (always stack; never take the order below zero)
 *  5. surcharges: percentage on the discounted amount, then cash
 *  6. tax (extracted when prices are tax-inclusive, added otherwise)
 *  7. rounding in the guest's favour        (only when a system rounding row exists on the order)
 */
class TotalsService
{
    public function forOrder(Order $order): array
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $rows = $order->relationLoaded('discounts') ? $order->discounts : $order->discounts()->get();

        return $this->compute($items, (float) $order->discount_pct, (float) $order->surcharge_pct, $rows);
    }

    /**
     * @param  Collection<int, OrderItem>  $items  live (not deleted) rows of one order
     * @param  Collection<int, Discount>|null  $adjustments  the order's discount rows
     * @return array<string, mixed>
     */
    public function compute(Collection $items, float $discountPct = 0.0, float $surchargePct = 0.0, ?Collection $adjustments = null, bool $applyRounding = true): array
    {
        $adj = ($adjustments ?? collect())->values();
        // Pre-Phase-7 callers pass two percentages; treat them as plain manual rows.
        if ($discountPct > 0) {
            $adj->push(new Discount(['type' => 'percent', 'sign' => -1, 'value' => $discountPct, 'stackable' => true]));
        }
        if ($surchargePct > 0) {
            $adj->push(new Discount(['type' => 'percent', 'sign' => 1, 'value' => $surchargePct, 'stackable' => true]));
        }

        $modsByParent = $items->where('is_modifier', true)->groupBy('parent_id');

        $lines = [];
        $itemOfLine = [];
        $units = [];
        $subtotal = 0;
        $count = 0.0;

        foreach ($items as $line) {
            if ($line->is_modifier || $line->is_comment) {
                continue;
            }
            $base = self::cents($line->unit_price);
            // Modifiers charge only units above the recipe quantity; a half-pizza topping is half price.
            $mods = 0;
            foreach ($modsByParent->get($line->id, collect()) as $mod) {
                $unitsOver = max(0, (float) $mod->qty - (float) $mod->default_qty);
                $mods += (int) round(self::cents($mod->unit_price) * $unitsOver * ($mod->half ? 0.5 : 1), 0, PHP_ROUND_HALF_UP);
            }
            // A weighed line's quantity is a weight, so modifiers are charged once, not per kilo.
            $weighed = $line->entry_source !== null;
            $lineCents = $weighed
                ? (int) round($line->qty * $base, 0, PHP_ROUND_HALF_UP) + $mods
                : (int) round($line->qty * ($base + $mods), 0, PHP_ROUND_HALF_UP);
            $unit = $weighed ? $base : $base + $mods;
            $subtotal += $lineCents;
            $itemOfLine[$line->id] = $line->item_id;
            $count += $weighed ? 1 : $line->qty;
            $lines[$line->id] = [
                'item_id' => $line->id,
                'unit_price' => self::fmt($unit),
                'qty' => (float) $line->qty,
                'line_total' => self::fmt($lineCents),
                'discount' => '0.00',
                'discounted' => false,
                'flyer' => false,
                '_cents' => $lineCents,
            ];
            if (! $weighed && $line->qty >= 1 && $lineCents > 0) {
                $each = (int) round($lineCents / $line->qty);
                for ($n = 0, $max = (int) floor($line->qty); $n < $max; $n++) {
                    $units[] = ['line' => $line->id, 'cents' => $each];
                }
            }
        }

        $amounts = [];        // discount row id => signed cents effect (negative = reduces the bill)
        $lineDisc = 0;
        $lineSur = 0;
        $lineAdjByLine = [];

        // 2a. Line-level rows.
        foreach ($adj->filter(fn (Discount $d) => $d->order_item_id !== null && isset($lines[$d->order_item_id])) as $d) {
            $lineCents = $lines[$d->order_item_id]['_cents'];
            $left = $lineCents + ($lineAdjByLine[$d->order_item_id] ?? 0);
            $raw = $d->math() === 'percent' ? self::percentOf($lineCents, (float) $d->value) : self::cents($d->value);
            if ($d->isSurcharge()) {
                $effect = $raw;
                $lineSur += $raw;
            } else {
                $effect = -min($raw, max(0, $left));
                $lineDisc += -$effect;
            }
            $lineAdjByLine[$d->order_item_id] = ($lineAdjByLine[$d->order_item_id] ?? 0) + $effect;
            if ($d->id) {
                $amounts[$d->id] = $effect;
            }
        }

        // 2b. Flyers: N flyers need 2N qualifying units; the N cheapest units are free.
        $flyerTotal = 0;
        $flyerFree = 0;
        $flyerRows = $adj->filter(fn (Discount $d) => $d->type === 'flyer');
        $flyerCount = (int) $flyerRows->sum('value');
        if ($flyerCount > 0 && $units) {
            usort($units, fn ($a, $b) => [$a['cents'], $a['line']] <=> [$b['cents'], $b['line']]);
            $flyerFree = min($flyerCount, intdiv(count($units), 2));
            foreach (array_slice($units, 0, $flyerFree) as $u) {
                $left = $lines[$u['line']]['_cents'] + ($lineAdjByLine[$u['line']] ?? 0);
                $take = min($u['cents'], max(0, $left));
                $lineAdjByLine[$u['line']] = ($lineAdjByLine[$u['line']] ?? 0) - $take;
                $lines[$u['line']]['flyer'] = true;
                $flyerTotal += $take;
            }
            $first = $flyerRows->first();
            if ($first && $first->id) {
                $amounts[$first->id] = -$flyerTotal;
            }
        }

        $lineNet = [];
        foreach ($lines as $id => &$l) {
            $delta = $lineAdjByLine[$id] ?? 0;
            $lineNet[$id] = $l['_cents'] + $delta;
            $l['discount'] = self::fmt(max(0, -$delta));
            $l['discounted'] = $delta !== 0;
            $l['net_total'] = self::fmt($l['_cents'] + $delta);
            unset($l['_cents']);
        }
        unset($l);

        $base = $subtotal + array_sum($lineAdjByLine);

        // 3-5. Order-level rows.
        $orderRows = $adj->filter(fn (Discount $d) => $d->order_item_id === null && in_array($d->math(), ['percent', 'cash'], true));
        $pctDisc = $orderRows->filter(fn (Discount $d) => ! $d->isSurcharge() && $d->math() === 'percent')->values();
        $cashDisc = $orderRows->filter(fn (Discount $d) => ! $d->isSurcharge() && $d->math() === 'cash')->values();
        $pctSur = $orderRows->filter(fn (Discount $d) => $d->isSurcharge() && $d->math() === 'percent')->values();
        $cashSur = $orderRows->filter(fn (Discount $d) => $d->isSurcharge() && $d->math() === 'cash')->values();

        $pct = min(100.0, (float) $pctDisc->sum('value'));
        $pctCents = self::percentOf($base, $pct);
        foreach (self::allocate($pctDisc, $pctCents) as $id => $c) {
            $amounts[$id] = -$c;
        }

        $room = $base - $pctCents;
        $cashCents = 0;
        foreach ($cashDisc as $d) {
            $take = min(self::cents($d->value), max(0, $room - $cashCents));
            $cashCents += $take;
            if ($d->id) {
                $amounts[$d->id] = -$take;
            }
        }

        $afterDiscount = $base - $pctCents - $cashCents;
        $surPct = self::percentOf($afterDiscount, (float) $pctSur->sum('value'));
        foreach (self::allocate($pctSur, $surPct) as $id => $c) {
            $amounts[$id] = $c;
        }
        $surCash = 0;
        foreach ($cashSur as $d) {
            $c = self::cents($d->value);
            $surCash += $c;
            if ($d->id) {
                $amounts[$d->id] = $c;
            }
        }

        $discount = $lineDisc + $flyerTotal + $pctCents + $cashCents;
        $surcharge = $lineSur + $surPct + $surCash;
        $net = $subtotal - $discount + $surcharge;

        // 6. Tax and levies, line by line: each is worked out on what its non-exempt lines are worth after every discount and
        //    surcharge (order-level ones are shared over the lines pro rata), then added up per tax.
        $charges = TaxRules::charges();
        $taxLines = [];
        $exclusiveTotal = 0;
        $taxTotal = 0;
        if ($charges && $net > 0) {
            $exempt = TaxRules::exemptionsFor(array_values($itemOfLine));
            $sumNet = array_sum($lineNet);
            $alloc = [];
            foreach ($lineNet as $id => $n) {
                $alloc[$id] = $sumNet > 0 ? $n * $net / $sumNet : 0.0;
            }
            $extra = array_fill_keys(array_keys($lineNet), 0.0);   // exclusive tax already charged per line, for compound taxes
            foreach ($charges as $c) {
                $code = mb_strtolower((string) $c['code']);
                $rate = (float) $c['rate'];
                $inclusive = (bool) $c['inclusive'];
                $compound = ! $inclusive && ! empty($c['compound']);
                $T = 0.0;
                $amount = 0.0;
                $skipped = false;
                foreach ($alloc as $id => $a) {
                    if (in_array($code, $exempt[$itemOfLine[$id] ?? 0] ?? [], true)) {
                        $skipped = true;
                        $lines[$id]['tax_exempt'][] = (string) $c['code'];

                        continue;
                    }
                    $base = $a + ($compound ? $extra[$id] : 0.0);
                    $T += $base;
                    $part = $inclusive ? $base * $rate / (100 + $rate) : $base * $rate / 100;
                    $amount += $part;
                    if (! $inclusive) {
                        $extra[$id] += $part;
                    }
                }
                if (! $skipped && ! $compound) {   // nothing exempt: exactly the order's net, no float drift
                    $T = (float) $net;
                    $amount = $inclusive ? $net * $rate / (100 + $rate) : $net * $rate / 100;
                }
                $cents = (int) round(round($amount, 6), 0, PHP_ROUND_HALF_UP);
                $taxTotal += $cents;
                $exclusiveTotal += $inclusive ? 0 : $cents;
                $taxLines[] = ['code' => (string) $c['code'], 'name' => (string) $c['name'], 'kind' => (string) $c['kind'], 'rate' => $rate, 'inclusive' => $inclusive,
                    'taxable' => self::fmt((int) round($T)), 'taxable_cents' => (int) round($T), 'amount' => self::fmt($cents), 'amount_cents' => $cents];
            }
        } elseif ($charges) {
            foreach ($charges as $c) {
                $taxLines[] = ['code' => (string) $c['code'], 'name' => (string) $c['name'], 'kind' => (string) $c['kind'], 'rate' => (float) $c['rate'], 'inclusive' => (bool) $c['inclusive'],
                    'taxable' => self::fmt(0), 'taxable_cents' => 0, 'amount' => self::fmt(0), 'amount_cents' => 0];
            }
        }
        $tax = $taxTotal;
        $before = $net + $exclusiveTotal;
        $inclusive = $charges ? ! collect($charges)->contains(fn ($c) => ! $c['inclusive']) : (bool) config('pos.tax_inclusive', true);

        // 7. Rounding in the guest's favour: the dropped cents of the payable amount. Tax is worked out before it.
        $rounding = 0;
        $roundRow = $adj->first(fn (Discount $d) => $d->type === 'rounding');
        if ($applyRounding && $roundRow && $before > 0) {
            $rounding = $before % 100;
            if ($roundRow->id) {
                $amounts[$roundRow->id] = -$rounding;
            }
        }
        $total = $before - $rounding;

        return [
            'lines' => $lines,
            'row_amounts' => $amounts,
            'subtotal' => self::fmt($subtotal),
            'discount' => self::fmt($discount),
            'surcharge' => self::fmt($surcharge),
            'rounding' => self::fmt($rounding),
            'flyer_free_units' => $flyerFree,
            'tax' => self::fmt($tax),
            'taxes' => $taxLines,
            'tax_inclusive' => $inclusive,
            'total' => self::fmt($total),
            'item_count' => $count,
        ];
    }

    /** Number of whole units that could take a flyer right now. */
    public static function flyerUnits(Collection $items): int
    {
        return (int) $items->filter(fn (OrderItem $i) => ! $i->is_modifier && ! $i->is_comment && $i->entry_source === null && $i->qty >= 1 && (float) $i->unit_price > 0)
            ->sum(fn (OrderItem $i) => (int) floor($i->qty));
    }

    /**
     * Splits $cents over rows in proportion to their value; the last row takes the remainder so the parts add up exactly.
     *
     * @param  Collection<int, Discount>  $rows
     * @return array<int, int> row id => cents
     */
    private static function allocate(Collection $rows, int $cents): array
    {
        $out = [];
        $sum = (float) $rows->sum('value');
        $left = $cents;
        $n = $rows->count();
        foreach ($rows->values() as $i => $d) {
            $part = ($i === $n - 1 || $sum <= 0) ? $left : (int) round($cents * ((float) $d->value / $sum));
            $part = min($part, $left);
            $left -= $part;
            if ($d->id) {
                $out[$d->id] = $part;
            }
        }

        return $out;
    }

    public static function cents(float|int|string|null $amount): int
    {
        return (int) round(((float) $amount) * 100, 0, PHP_ROUND_HALF_UP);
    }

    public static function fmt(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    public static function percentOf(int $cents, float $pct): int
    {
        $basisPoints = (int) round($pct * 100);

        return intdiv($cents * $basisPoints + 5000, 10000);
    }
}

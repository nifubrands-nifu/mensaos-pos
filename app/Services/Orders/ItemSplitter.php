<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderGuest;
use App\Models\OrderItem;
use App\Services\AuditLogger;
use App\Support\AuditEvents;

/**
 * Splitting one serving (Order Guide §13). One function serves both the scissors on a line and
 * the equal-split control inside the divide dialog. Modifier rows hold per-unit counts, so copying
 * them to every fragment is the same as dividing them: each fragment's modifier set stays proportional.
 */
class ItemSplitter
{
    public function __construct(private readonly OrderMover $mover) {}

    /**
     * @param  array{guests?: int[], divisor?: int, first_part?: float|int|string}  $opt
     * @return array{fragments: list<array{id:int, guest:int, qty:float}>, warnings: list<string>}
     */
    public function split(Order $order, OrderItem $line, string $mode, array $opt): array
    {
        if ($order->order_type === 'quick_service') {
            throw new ApiException('Items cannot be split on a Quick Receipt.', 'CAPABILITY_UNAVAILABLE', 422);
        }
        $this->mover->assertPortionable($line);

        $total = (int) round($line->qty * 1000);
        $guestNo = (int) $line->guest_number;
        $allGuests = OrderGuest::where('order_id', $order->id)->orderBy('sequence_no')->pluck('sequence_no')->map(fn ($g) => (int) $g)->all();

        if ($mode === 'guests') {
            $guests = array_values(array_unique(array_map('intval', $opt['guests'] ?? $allGuests)));
            sort($guests);
            if (count($guests) < 2 || array_diff($guests, $allGuests)) {
                throw new ApiException('Choose two or more guests of this order to share it.', 'SPLIT_BAD_GUESTS', 422);
            }
            $targets = $guests;
            $n = count($guests);
        } elseif ($mode === 'parts') {
            $n = (int) ($opt['divisor'] ?? 0);
            if ($n < 2 || $n > 9) {
                throw new ApiException('The divisor must be between 2 and 9.', 'SPLIT_BAD_DIVISOR', 422);
            }
            $targets = array_fill(0, $n, $guestNo);   // parts stay under one guest; transfer them afterwards
        } elseif ($mode === 'unequal') {
            $first = (int) round(((float) ($opt['first_part'] ?? 0)) * 1000);
            if ($first < 1 || $first >= $total) {
                throw new ApiException('The first part must be more than 0 and less than the whole quantity.', 'SPLIT_BAD_PART', 422);
            }
            $targets = [$guestNo, $guestNo];
            $n = 2;
        } else {
            throw new ApiException('Split mode must be guests, parts or unequal.', 'BAD_REQUEST', 422);
        }

        if ($mode === 'unequal') {
            $parts = [$first, $total - $first];
        } else {
            $base = intdiv($total, $n);
            $parts = array_fill(0, $n, $base);
            $parts[$n - 1] += $total - $base * $n;
        }
        if (min($parts) < 1) {
            throw new ApiException('The smallest portion is 0.001, so this serving cannot be split that many ways.', 'SPLIT_TOO_SMALL', 422);
        }

        $before = ['qty' => (float) $line->qty, 'guest' => $guestNo];
        $fragments = [[$line, $parts[0] / 1000, $targets[0]]];
        $newQty = [$line->id => $parts[0] / 1000];
        for ($i = 1; $i < $n; $i++) {
            $f = $this->mover->fragment($line, $parts[$i] / 1000, $targets[$i]);
            $fragments[] = [$f, $parts[$i] / 1000, $targets[$i]];
            $newQty[$f->id] = $parts[$i] / 1000;
        }
        $this->mover->splitStock($line, $newQty, $total / 1000);
        $line->update(['qty' => $parts[0] / 1000, 'guest_number' => $targets[0]]);
        OrderItem::where('parent_id', $line->id)->update(['guest_number' => $targets[0]]);

        AuditLogger::log(AuditEvents::ITEM_SPLIT, $order->id, ['item' => $line->name, 'mode' => $mode, 'parts' => array_map(fn ($p) => $p / 1000, $parts)], null, null, [
            'entity_type' => 'order_item', 'entity_id' => $line->id, 'before' => $before,
        ]);

        return [
            'fragments' => array_map(fn ($f) => ['id' => $f[0]->id, 'guest' => $f[2], 'qty' => $f[1]], $fragments),
            'warnings' => array_values(array_filter([$this->mover->fixedDiscountWarning($order)])),
        ];
    }
}

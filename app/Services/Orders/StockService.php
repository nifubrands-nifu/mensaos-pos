<?php

namespace App\Services\Orders;

use App\Models\Catalog\Item;
use App\Models\Catalog\OutOfStock;
use App\Models\OrderItem;
use App\Models\StockMovement;
use Illuminate\Support\Collection;

/**
 * Ingredient write-off. A line is written off from its recipe, then adjusted by
 * what was actually served: removed modifiers drop out, added ones are added,
 * containers are written off exactly as used. Movements are written when the
 * line is sent to the kitchen, because that is when the food is committed.
 */
class StockService
{
    /**
     * Ingredient id => quantity consumed by one stored line (negative never; callers sign it).
     *
     * @return array<int, float>
     */
    public function consumption(OrderItem $line, ItemEntry $entry): array
    {
        if (! $line->item_id || $line->is_comment) {
            return [];
        }
        $items = [Item::with(['modifierGroups.options', 'recipe'])->find($line->item_id)];
        if ($line->split_item_id) {
            $items[] = Item::with(['modifierGroups.options', 'recipe'])->find($line->split_item_id);
        }
        $items = array_values(array_filter($items));
        if (! $items) {
            return [];
        }

        $factor = count($items) > 1 ? 0.5 : 1.0;
        $weighed = $line->entry_source !== null;
        $mult = $weighed ? 1.0 : (float) $line->qty;
        $out = [];
        $add = function (int $ing, float $q) use (&$out) {
            $out[$ing] = ($out[$ing] ?? 0.0) + $q;
        };

        foreach ($items as $item) {
            foreach ($item->recipe as $rc) {
                $add($rc->ingredient_id, (float) $rc->qty * (float) $line->qty * $factor);
            }
        }

        $rows = OrderItem::where('parent_id', $line->id)->where('is_modifier', true)->get();
        $whole = $rows->whereNotNull('option_id')->where('half', 0)->keyBy('option_id');
        $halves = $rows->whereNotNull('option_id')->where('half', '>', 0)->groupBy('option_id');

        foreach ($entry->groups(...$items) as $g) {
            foreach ($g->options as $o) {
                if (! $o->ingredient_id) {
                    continue;
                }
                $qty = $whole->has($o->id) ? (float) $whole[$o->id]->qty : (float) $o->default_qty;
                foreach ($halves->get($o->id, collect()) as $h) {
                    $qty += (float) $h->qty * 0.5;
                }
                if ($qty > 0) {
                    $add($o->ingredient_id, $qty * (float) $o->ingredient_qty * $mult);
                }
            }
        }

        foreach ($rows->whereNotNull('ingredient_id') as $c) {
            $add($c->ingredient_id, (float) $c->qty);   // containers: exactly as used
        }

        return $out;
    }

    /** @param Collection<int, OrderItem> $lines the lines just sent */
    public function writeOff(Collection $lines, ?int $staffId): void
    {
        $entry = new ItemEntry;
        foreach ($lines as $line) {
            foreach ($this->consumption($line, $entry) as $ing => $q) {
                if ($q > 0) {
                    StockMovement::create([
                        'ingredient_id' => $ing, 'order_id' => $line->order_id, 'order_item_id' => $line->id,
                        'qty' => -round($q, 4), 'reason' => 'sale', 'created_by_staff_id' => $staffId,
                    ]);
                }
            }
            (new \App\Services\Shelf\ShelfLife)->sold($line);   // a dish cooked ahead sells from its oldest batch
            // A counted item with a balance runs down as it is sold.
            if ($line->item_id) {
                $oos = OutOfStock::where('item_id', $line->item_id)->first();
                if ($oos && $oos->balance !== null) {
                    $oos->update(['balance' => max(0, (float) $oos->balance - (float) $line->qty)]);
                }
            }
        }
    }

    /** Puts back what a sent line took, when it is deleted before cooking started. */
    public function reverse(OrderItem $line, ?int $staffId): void
    {
        (new \App\Services\Shelf\ShelfLife)->returned($line);
        $net = StockMovement::where('order_item_id', $line->id)->selectRaw('ingredient_id, SUM(qty) as q')->groupBy('ingredient_id')->get();
        foreach ($net as $n) {
            if ((float) $n->q < 0) {
                StockMovement::create([
                    'ingredient_id' => $n->ingredient_id, 'order_id' => $line->order_id, 'order_item_id' => $line->id,
                    'qty' => round(-(float) $n->q, 4), 'reason' => 'return', 'created_by_staff_id' => $staffId,
                ]);
            }
        }
    }

    /** A post-cook weight change moves only the recipe part; modifiers and containers don't scale with weight. */
    public function weightChanged(OrderItem $line, float $oldQty, float $newQty, ?int $staffId): void
    {
        $item = Item::with('recipe')->find($line->item_id);
        foreach ($item?->recipe ?? [] as $rc) {
            $delta = ($newQty - $oldQty) * (float) $rc->qty;
            if (abs($delta) > 0.00005) {
                StockMovement::create([
                    'ingredient_id' => $rc->ingredient_id, 'order_id' => $line->order_id, 'order_item_id' => $line->id,
                    'qty' => -round($delta, 4), 'reason' => 'weight_adjustment', 'created_by_staff_id' => $staffId,
                ]);
            }
        }
    }
}

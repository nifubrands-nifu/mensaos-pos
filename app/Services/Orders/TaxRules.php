<?php

namespace App\Services\Orders;

use App\Models\Catalog\Category;
use App\Models\Catalog\Item;
use Illuminate\Support\Facades\DB;

/**
 * Which taxes and levies are in force and which of them each item is exempt from.
 *
 * The Back Office defines every tax and levy (entity "tax") and may exempt a whole category (and everything under it)
 * or single items. An item is exempt from a tax when it lists it, or when any category it sits in (or any parent of that
 * category) lists it. An item with "own_tax_only" ignores its categories and uses its own list alone.
 */
class TaxRules
{
    /**
     * @return list<array{code:string,name:string,rate:float,inclusive:bool,kind:string,compound:bool}> in the order they are worked out
     */
    public static function charges(): array
    {
        $list = (array) config('pos.taxes', []);
        if ($list) {
            return array_values($list);
        }
        $rate = (float) config('pos.tax_rate', 0);

        return $rate > 0 ? [['code' => 'TAX', 'name' => 'Tax', 'rate' => $rate, 'inclusive' => (bool) config('pos.tax_inclusive', true), 'kind' => 'tax', 'compound' => false]] : [];
    }

    /**
     * @param  array<int,int|null>  $itemIds  any ids; null / unknown ones are fully taxed
     * @return array<int, list<string>> item id => lower-case codes it is exempt from (only items that are exempt from something)
     */
    public static function exemptionsFor(array $itemIds): array
    {
        $itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
        if (! $itemIds) {
            return [];
        }
        $cats = Category::query()->get(['id', 'parent_id', 'exempt_taxes'])->keyBy('id');
        $catEx = [];
        foreach ($cats as $c) {   // a category inherits what its parents are exempt from
            $set = [];
            for ($n = $c, $guard = 0; $n && $guard < 20; $n = $n->parent_id ? ($cats[$n->parent_id] ?? null) : null, $guard++) {
                $set = array_merge($set, self::lower($n->exempt_taxes));
            }
            $catEx[$c->id] = $set;
        }
        $inCats = DB::table('category_items')->whereIn('item_id', $itemIds)->whereNotNull('category_id')->get(['item_id', 'category_id'])->groupBy('item_id');
        $out = [];
        foreach (Item::whereIn('id', $itemIds)->get(['id', 'exempt_taxes', 'own_tax_only']) as $item) {
            $set = self::lower($item->exempt_taxes);
            if (! $item->own_tax_only) {
                foreach ($inCats->get($item->id, collect()) as $row) {
                    $set = array_merge($set, $catEx[$row->category_id] ?? []);
                }
            }
            if ($set) {
                $out[$item->id] = array_values(array_unique($set));
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function lower(mixed $v): array
    {
        return array_values(array_filter(array_map(fn ($x) => mb_strtolower(trim((string) $x)), (array) $v), fn ($x) => $x !== ''));
    }
}

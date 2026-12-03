<?php

namespace App\Services\Catalog;

use App\Models\Catalog\Category;
use App\Models\Catalog\CategoryItem;
use App\Models\Catalog\Item;
use App\Models\Catalog\PriceList;
use App\Models\Catalog\ModifierGroup;
use App\Models\Catalog\SizeScale;
use Illuminate\Support\Facades\DB;

/** The POS menu as one array in the format the Back Office imports (mentor-pos-catalog-1). Read only. */
class CatalogExporter
{
    /** @return array<string, mixed> */
    public function export(): array
    {
        $lists = PriceList::orderBy('id')->get();
        $listCode = $lists->pluck('code', 'id');
        $cats = Category::orderBy('position')->get();
        $catCode = $cats->pluck('code', 'id');
        $links = CategoryItem::orderBy('position')->get()->groupBy('item_id');
        $scales = SizeScale::pluck('code', 'id');
        $sizes = DB::table('sizes')->pluck('name', 'id');
        $groups = DB::table('item_modifier_groups')->join('modifier_groups', 'modifier_groups.id', '=', 'item_modifier_groups.modifier_group_id')->orderBy('item_modifier_groups.position')
            ->get(['item_modifier_groups.item_id', 'modifier_groups.code'])->groupBy('item_id');
        $prices = DB::table('item_prices')->get()->groupBy('item_id');

        $items = Item::where('is_active', true)->orderBy('id')->get()->map(function (Item $i) use ($links, $catCode, $scales, $sizes, $groups, $prices, $listCode) {
            $l = $links->get($i->id, collect());
            $pr = [];
            foreach ($prices->get($i->id, collect()) as $p) {
                $key = $listCode[$p->price_list_id] ?? null;
                if (! $key) {
                    continue;
                }
                if ($p->size_id) {
                    $pr[$key][$sizes[$p->size_id] ?? '?'] = (float) $p->price;
                } else {
                    $pr[$key] = (float) $p->price;
                }
            }

            return ['sku' => $i->sku, 'name' => $i->name, 'categories' => $l->pluck('category_id')->filter()->map(fn ($c) => $catCode[$c] ?? null)->filter()->values()->all(), 'position' => (int) ($l->first()->position ?? 0),
                'course' => $i->course, 'description' => $i->description, 'icon' => $i->icon, 'barcode' => $i->barcode, 'allergens' => $i->allergens ?? [], 'size_scale' => $i->size_scale_id ? ($scales[$i->size_scale_id] ?? null) : null,
                'modifier_groups' => $groups->get($i->id, collect())->pluck('code')->all(), 'weighed' => (bool) $i->is_weighed, 'splittable' => (bool) $i->is_splittable, 'prices' => $pr];
        })->all();

        $out = ['format' => 'mentor-pos-catalog-1', 'exported_at' => now()->toIso8601String(),
            'price_lists' => $lists->map(fn ($l) => ['code' => $l->code, 'name' => $l->name, 'default' => (bool) $l->is_default, 'priority' => (int) $l->priority, 'days' => $l->days ?? [],
                'from' => $l->starts_at ? substr($l->starts_at, 0, 5) : null, 'to' => $l->ends_at ? substr($l->ends_at, 0, 5) : null])->all(),
            'categories' => $cats->map(fn ($c) => ['code' => $c->code, 'name' => $c->name, 'parent' => $c->parent_id ? ($catCode[$c->parent_id] ?? null) : null, 'position' => (int) $c->position, 'color' => $c->color, 'light' => (bool) $c->is_light])->all(),
            'size_scales' => SizeScale::orderBy('id')->get()->map(fn ($sc) => ['code' => $sc->code, 'name' => $sc->name,
                'sizes' => DB::table('sizes')->where('size_scale_id', $sc->id)->orderBy('position')->get()->map(fn ($z) => ['name' => $z->name, 'default' => (bool) $z->is_default])->all()])->all(),
            'modifier_groups' => ModifierGroup::orderBy('id')->get()->map(fn ($g) => ['code' => $g->code, 'name' => $g->title, 'min' => (int) $g->min_select, 'max' => $g->max_select, 'optional_for_all' => (bool) $g->is_optional_for_all,
                'options' => DB::table('modifier_options')->where('modifier_group_id', $g->id)->orderBy('position')->get()->map(fn ($o) => ['name' => $o->name, 'price' => (float) $o->price_delta, 'default' => (bool) $o->is_default])->all()])->all(),
            'items' => $items];
        return $out;
    }
}

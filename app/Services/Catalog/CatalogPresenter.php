<?php

namespace App\Services\Catalog;

use App\Models\Catalog\Category;
use App\Models\Catalog\CategoryItem;
use App\Models\Catalog\Item;
use App\Models\Catalog\QuickMenu;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Read model for the catalog API. The browser renders exactly what this returns; it never prices anything. */
class CatalogPresenter
{
    public function __construct(private readonly PriceResolver $prices) {}

    /** @return array{tree: array, quick_menus: array} */
    public function menu(?CarbonInterface $at = null): array
    {
        $items = $this->loadItems();

        return [
            'tree' => $this->tree($items, $at),
            'quick_menus' => $this->quickMenus($items, $at),
            'quick_payments' => (array) (\App\Services\Sync\SyncState::get('quick_payments') ?: []),
            'containers' => \App\Models\Catalog\Ingredient::where('is_container', true)->orderBy('name')->get()
                ->map(fn ($c) => ['code' => $c->code, 'name' => $c->name, 'tare_kg' => $c->tare_kg])->all(),
        ];
    }

    public function item(Item $item, ?CarbonInterface $at = null): array
    {
        $item->load($this->itemRelations());

        return $this->itemPayload($item, $at);
    }

    /** @param Collection<int, Item>|null $items */
    public function tree(?Collection $items = null, ?CarbonInterface $at = null): array
    {
        $items ??= $this->loadItems();
        $categories = Category::orderBy('position')->get();
        $links = CategoryItem::orderBy('position')->get()->groupBy('category_id');

        $build = function (?int $parentId) use (&$build, $categories, $links, $items, $at): array {
            $nodes = [];
            foreach ($links->get($parentId ?? '', collect()) as $link) {
                if ($item = $items->get($link->item_id)) {
                    $nodes[] = ['type' => 'item'] + $this->itemPayload($item, $at);
                }
            }
            foreach ($categories->where('parent_id', $parentId) as $cat) {
                $nodes[] = [
                    'type' => 'category', 'id' => $cat->id, 'code' => $cat->code, 'name' => $cat->name,
                    'color' => $cat->color, 'light' => $cat->is_light || self::lightColor($cat->color), 'image' => \App\Services\Look\MenuImages::url($cat->image_sha),
                    'children' => $build($cat->id),
                ];
            }

            return $nodes;
        };

        return $build(null);
    }

    /** @param Collection<int, Item>|null $items */
    public function quickMenus(?Collection $items = null, ?CarbonInterface $at = null): array
    {
        $items ??= $this->loadItems();

        $today = strtoupper(substr(now()->format('D'), 0, 3));   // MON..SUN

        return QuickMenu::with('items')->orderBy('position')->get()
            ->filter(fn (QuickMenu $m) => empty($m->weekdays) || in_array($today, (array) $m->weekdays, true))->values()->map(fn (QuickMenu $m) => [
            'id' => $m->id, 'code' => $m->code, 'name' => $m->name,
            'items' => $m->items->map(fn ($i) => $items->get($i->id))->filter()
                ->map(fn (Item $i) => $this->itemPayload($i, $at))->values()->all(),
        ])->all();
    }

    /** True when dark text reads better on this #rrggbb colour (anything else, or none, is false). */
    private static function lightColor(?string $hex): bool
    {
        return $hex && preg_match('/^#[0-9a-fA-F]{6}$/', $hex) && \App\Services\Look\ThemeService::isLight(strtolower($hex));
    }

    /** @return string[] */
    private function itemRelations(): array
    {
        return ['sizeScale.sizes', 'prices', 'modifierGroups.options', 'outOfStock', 'recipe'];
    }

    /** @return Collection<int, Item> keyed by id */
    private function loadItems(): Collection
    {
        return Item::with($this->itemRelations())->where('is_active', true)->get()->keyBy('id');
    }

    private function itemPayload(Item $item, ?CarbonInterface $at): array
    {
        $sizes = [];
        $headline = null;

        if ($item->sizeScale) {
            foreach ($item->sizeScale->sizes as $size) {
                $p = $this->prices->resolve($item, $size->id, $at);
                $sizes[] = [
                    'id' => $size->id, 'name' => $size->name, 'default' => $size->is_default,
                    'price' => $p['price'] ?? null, 'price_list_id' => $p['price_list_id'] ?? null,
                ];
                if ($size->is_default) {
                    $headline = $p;
                }
            }
        } else {
            $headline = $this->prices->resolve($item, null, $at);
        }

        $oos = $item->outOfStock;

        return [
            'id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'price' => $headline['price'] ?? '0.00',
            'price_list_id' => $headline['price_list_id'] ?? null,
            'icon' => $item->icon,
            'color' => $item->color,
            'light' => self::lightColor($item->color),
            'image' => \App\Services\Look\MenuImages::url($item->image_sha),
            'course' => $item->course,
            'allergen' => $item->has_allergens,
            'allergens' => $item->allergens,
            'weight' => $item->weight,
            'description' => $item->description,
            'nutrition' => $item->nutrition,
            'sizes' => $sizes,
            'weighed' => $item->is_weighed,
            'portions_g' => $item->is_weighed ? array_values((array) ($item->weight_portions ?? [])) : [],
            'adjust_weight_after_cook' => $item->adjust_weight_after_cook,
            'scheme' => $item->scheme_code,
            'splittable' => $item->is_splittable,
            'default_course' => $item->default_course_no,
            'modifier_groups' => (new \App\Services\Orders\ItemEntry)->groups($item)->map(fn ($g) => [
                'id' => $g->id, 'title' => $g->title, 'min' => $g->min_select, 'max' => $g->max_select,
                'optional' => $g->min_select === 0, 'for_all' => $g->is_optional_for_all,
                'options' => $g->options->map(fn ($o) => [
                    'id' => $o->id, 'name' => $o->name, 'price' => (string) $o->price_delta, 'default' => $o->is_default,
                    'default_qty' => $o->default_qty, 'max_qty' => $o->max_qty, 'hide_if_default' => $o->hide_if_default,
                ])->values()->all(),
            ])->values()->all(),
            'blocked_options' => $item->sizeScale
                ? \Illuminate\Support\Facades\DB::table('option_size_blocks')
                    ->whereIn('size_id', $item->sizeScale->sizes->pluck('id'))->get()
                    ->groupBy('size_id')->map(fn ($r) => $r->pluck('modifier_option_id')->all())->all()
                : [],
            'out_of_stock' => $oos !== null && ($oos->balance === null || (float) $oos->balance <= 0),   // a counted item ("2 left") is still sold until the count is used up
            'balance' => $oos?->balance,
            'shelf_portions' => \App\Services\Shelf\ShelfLife::portionsForCashier()[$item->id] ?? null,   // unexpired portions of a dish cooked ahead (only when the Back Office shows them to cashiers)
        ];
    }
}

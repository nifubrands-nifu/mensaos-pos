<?php

namespace App\Services\Catalog;

use App\Models\Catalog\Category;
use App\Models\Catalog\CategoryItem;
use App\Models\Catalog\Item;
use App\Models\Catalog\Ingredient;
use App\Models\Catalog\ItemPrice;
use App\Models\Catalog\RecipeComponent;
use App\Models\Catalog\ModifierGroup;
use App\Models\Catalog\PriceList;
use App\Models\Catalog\QuickMenu;
use App\Models\Catalog\Size;
use App\Models\Catalog\SizeScale;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Loads a catalog file (see database/catalog/menu.json). Stands in for
 * inbound Back Office sync until Phase 12. Re-running it is safe: everything
 * is matched on its `code` / `sku`, so it updates rather than duplicates.
 * The file is validated up front and written in one transaction, so a bad
 * file changes nothing.
 */
class CatalogImporter
{
    /**
     * @param  bool  $prune  deactivate items, and delete categories and quick menus, that the file no longer lists
     * @return array<string, int> counts
     */
    public function import(array $data, bool $prune = false): array
    {
        $errors = $this->validate($data);
        if ($errors) {
            throw new InvalidArgumentException("Catalog file is not valid:\n - ".implode("\n - ", $errors));
        }

        return DB::transaction(function () use ($data, $prune) {
            $lists = $this->priceLists($data['price_lists'] ?? []);
            $scales = $this->sizeScales($data['size_scales'] ?? []);
            $ingredients = $this->ingredients($data['ingredients'] ?? []);
            $groups = $this->modifierGroups($data['modifier_groups'] ?? [], $ingredients);
            $items = $this->items($data['items'] ?? [], $lists, $scales, $groups, $ingredients);
            $this->tree($data['tree'] ?? [], $items, $prune);
            $this->quickMenus($data['quick_menus'] ?? [], $items, $prune);

            if ($prune) {
                Item::whereNotIn('sku', array_column($data['items'] ?? [], 'sku'))->update(['is_active' => false]);
            }

            $counts = [
                'price_lists' => count($lists), 'size_scales' => count($scales), 'modifier_groups' => count($groups),
                'items' => count($items), 'categories' => Category::count(), 'quick_menus' => QuickMenu::count(),
            ];
            AuditLogger::log(AuditEvents::CATALOG_IMPORTED, null, $counts + ['pruned' => $prune]);

            return $counts;
        });
    }

    /** @return string[] */
    public function validate(array $d): array
    {
        $e = [];
        $listCodes = [];
        $defaults = 0;
        foreach ($d['price_lists'] ?? [] as $i => $l) {
            $code = $l['code'] ?? null;
            if (! $code || ! ($l['name'] ?? null)) {
                $e[] = "price_lists[$i] needs code and name";
                continue;
            }
            $listCodes[$code] = true;
            $defaults += ! empty($l['default']) ? 1 : 0;
            foreach (['from', 'to'] as $k) {
                if (isset($l[$k]) && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $l[$k])) {
                    $e[] = "price list $code: $k must be HH:MM";
                }
            }
            foreach ($l['days'] ?? [] as $day) {
                if (! is_int($day) || $day < 1 || $day > 7) {
                    $e[] = "price list $code: days must be ISO weekdays 1-7";
                }
            }
        }
        if ($defaults > 1) {
            $e[] = 'only one price list may be the default';
        }
        $defaultCode = null;
        foreach ($d['price_lists'] ?? [] as $l) {
            if (! empty($l['default'])) {
                $defaultCode = $l['code'];
            }
        }
        $defaultCode ??= PriceList::where('is_default', true)->value('code');
        if (! $defaultCode) {
            $e[] = 'there must be a default price list';
        }
        $allLists = $listCodes + PriceList::pluck('id', 'code')->map(fn () => true)->all();

        $scaleSizes = [];
        foreach ($d['size_scales'] ?? [] as $i => $s) {
            if (! ($s['code'] ?? null) || empty($s['sizes'])) {
                $e[] = "size_scales[$i] needs code and sizes";
                continue;
            }
            $names = array_column($s['sizes'], 'name');
            if (count($names) !== count(array_unique($names))) {
                $e[] = "size scale {$s['code']}: duplicate size names";
            }
            if (count(array_filter($s['sizes'], fn ($z) => ! empty($z['default']))) !== 1) {
                $e[] = "size scale {$s['code']}: exactly one size must be the default";
            }
            $scaleSizes[$s['code']] = $names;
        }
        foreach (SizeScale::with('sizes')->get() as $s) {
            $scaleSizes[$s->code] ??= $s->sizes->pluck('name')->all();
        }

        $ingCodes = [];
        foreach ($d['ingredients'] ?? [] as $i => $ing) {
            if (! ($ing['code'] ?? null) || ! ($ing['name'] ?? null)) {
                $e[] = "ingredients[$i] needs code and name";
                continue;
            }
            $ingCodes[$ing['code']] = true;
            if (! in_array($ing['unit'] ?? 'pc', ['kg', 'l', 'pc'], true)) {
                $e[] = "ingredient {$ing['code']}: unit must be kg, l or pc";
            }
            if (! empty($ing['container']) && ! isset($ing['tare_kg'])) {
                $e[] = "container {$ing['code']} needs tare_kg";
            }
        }
        $ingCodes += Ingredient::pluck('id', 'code')->map(fn () => true)->all();

        $sizeRefs = [];
        foreach ($scaleSizes as $scaleCode => $names) {
            foreach ($names as $n) {
                $sizeRefs["$scaleCode/$n"] = true;
            }
        }

        $groupCodes = [];
        foreach ($d['modifier_groups'] ?? [] as $i => $g) {
            if (! ($g['code'] ?? null) || ! ($g['title'] ?? null)) {
                $e[] = "modifier_groups[$i] needs code and title";
                continue;
            }
            $groupCodes[$g['code']] = true;
            if (isset($g['max']) && $g['max'] < ($g['min'] ?? 0)) {
                $e[] = "modifier group {$g['code']}: max is below min";
            }
            foreach ($g['options'] ?? [] as $o) {
                $name = $o['name'] ?? '?';
                if (isset($o['max_qty']) && $o['max_qty'] < ($o['default_qty'] ?? 0)) {
                    $e[] = "modifier {$g['code']}/$name: max_qty is below default_qty";
                }
                if (isset($o['ingredient']) && ! isset($ingCodes[$o['ingredient']])) {
                    $e[] = "modifier {$g['code']}/$name uses unknown ingredient {$o['ingredient']}";
                }
                foreach ($o['blocked_sizes'] ?? [] as $ref) {
                    isset($sizeRefs[$ref]) || $e[] = "modifier {$g['code']}/$name blocks unknown size $ref (use scale/size)";
                }
            }
        }
        $groupCodes += ModifierGroup::pluck('id', 'code')->map(fn () => true)->all();

        $skus = [];
        $names = [];
        foreach ($d['items'] ?? [] as $i => $it) {
            $sku = $it['sku'] ?? null;
            if (! $sku || ! ($it['name'] ?? null)) {
                $e[] = "items[$i] needs sku and name";
                continue;
            }
            isset($skus[$sku]) && $e[] = "duplicate sku $sku";
            isset($names[$it['name']]) && $e[] = "duplicate item name {$it['name']} (the Order Screen looks items up by name)";
            $skus[$sku] = true;
            $names[$it['name']] = true;

            $prices = $it['prices'] ?? [];
            if (! isset($prices[$defaultCode ?? ''])) {
                $e[] = "item $sku has no price on the default list ($defaultCode)";
            }
            foreach ($prices as $code => $p) {
                if (! isset($allLists[$code])) {
                    $e[] = "item $sku prices unknown list $code";
                }
                if (isset($it['size_scale'])) {
                    $need = $scaleSizes[$it['size_scale']] ?? null;
                    if ($need === null) {
                        $e[] = "item $sku uses unknown size scale {$it['size_scale']}";
                    } elseif (! is_array($p) || array_diff($need, array_keys($p)) || array_diff(array_keys($p), $need)) {
                        $e[] = "item $sku list $code: needs one price per size (".implode(', ', $need).')';
                    }
                } elseif (! is_numeric($p)) {
                    $e[] = "item $sku list $code: price must be a number";
                }
                foreach ((array) $p as $v) {
                    if (! is_numeric($v) || $v < 0) {
                        $e[] = "item $sku list $code: bad price";
                        break;
                    }
                }
            }
            foreach ($it['modifier_groups'] ?? [] as $gc) {
                isset($groupCodes[$gc]) || $e[] = "item $sku uses unknown modifier group $gc";
            }
            foreach ($it['recipe'] ?? [] as $rc) {
                isset($ingCodes[$rc['ingredient'] ?? '']) || $e[] = "item $sku recipe uses unknown ingredient ".($rc['ingredient'] ?? '?');
            }
            if (isset($it['default_course']) && ! is_int($it['default_course']) && ! in_array($it['default_course'], config('pos.courses.names'), true)) {
                $e[] = "item $sku: default_course must be a course number or one of the configured course names";
            }
            if (! empty($it['splittable']) && empty($it['scheme'])) {
                $e[] = "item $sku is splittable but has no scheme";
            }
        }

        $catCodes = [];
        $walk = function (array $nodes) use (&$walk, &$e, &$catCodes, $skus): void {
            foreach ($nodes as $n) {
                if (isset($n['item'])) {
                    isset($skus[$n['item']]) || $e[] = "tree lists unknown item {$n['item']}";
                    continue;
                }
                $code = $n['code'] ?? null;
                if (! $code || ! ($n['name'] ?? null)) {
                    $e[] = 'every tree category needs code and name';
                    continue;
                }
                isset($catCodes[$code]) && $e[] = "duplicate category code $code";
                $catCodes[$code] = true;
                if (isset($n['color']) && ! preg_match('/^#[0-9A-Fa-f]{6}$/', $n['color'])) {
                    $e[] = "category $code: color must be #RRGGBB";
                }
                foreach ($n['items'] ?? [] as $sku) {
                    isset($skus[$sku]) || $e[] = "category $code lists unknown item $sku";
                }
                $walk($n['children'] ?? []);
            }
        };
        $walk($d['tree'] ?? []);

        foreach ($d['quick_menus'] ?? [] as $i => $q) {
            if (! ($q['code'] ?? null) || ! ($q['name'] ?? null)) {
                $e[] = "quick_menus[$i] needs code and name";
                continue;
            }
            foreach ($q['items'] ?? [] as $sku) {
                isset($skus[$sku]) || $e[] = "quick menu {$q['code']} lists unknown item $sku";
            }
        }

        return array_values(array_unique($e));
    }

    /** @return array<string, PriceList> */
    private function priceLists(array $rows): array
    {
        $out = [];
        if (collect($rows)->contains(fn ($l) => ! empty($l['default']))) {
            PriceList::query()->update(['is_default' => false]);
        }
        foreach ($rows as $l) {
            $out[$l['code']] = PriceList::updateOrCreate(['code' => $l['code']], [
                'name' => $l['name'],
                'is_default' => ! empty($l['default']),
                'priority' => $l['priority'] ?? 0,
                'days' => $l['days'] ?? null,
                'starts_at' => isset($l['from']) ? $l['from'].':00' : null,
                'ends_at' => isset($l['to']) ? $l['to'].':00' : null,
                'is_active' => $l['active'] ?? true,
            ]);
        }

        return $out + PriceList::get()->keyBy('code')->all();
    }

    /** @return array<string, SizeScale> */
    private function sizeScales(array $rows): array
    {
        $out = [];
        foreach ($rows as $s) {
            $scale = SizeScale::updateOrCreate(['code' => $s['code']], ['name' => $s['name'] ?? $s['code']]);
            $keep = [];
            foreach ($s['sizes'] as $pos => $z) {
                $keep[] = Size::updateOrCreate(
                    ['size_scale_id' => $scale->id, 'name' => $z['name']],
                    ['position' => $pos, 'is_default' => ! empty($z['default'])],
                )->id;
            }
            Size::where('size_scale_id', $scale->id)->whereNotIn('id', $keep)->delete();
            $out[$s['code']] = $scale->load('sizes');
        }

        return $out + SizeScale::with('sizes')->get()->keyBy('code')->all();
    }

    /** @return array<string, Ingredient> */
    private function ingredients(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r['code']] = Ingredient::updateOrCreate(['code' => $r['code']], [
                'name' => $r['name'], 'unit' => $r['unit'] ?? 'pc',
                'is_container' => ! empty($r['container']), 'tare_kg' => $r['tare_kg'] ?? null,
            ]);
        }

        return $out + Ingredient::get()->keyBy('code')->all();
    }

    /** @param array<string, Ingredient> $ingredients @return array<string, ModifierGroup> */
    private function modifierGroups(array $rows, array $ingredients): array
    {
        $out = [];
        foreach ($rows as $g) {
            $group = ModifierGroup::updateOrCreate(['code' => $g['code']], [
                'title' => $g['title'], 'min_select' => $g['min'] ?? 0, 'max_select' => $g['max'] ?? null,
                'is_optional_for_all' => ! empty($g['optional_for_all']),
            ]);
            $keep = [];
            foreach ($g['options'] ?? [] as $pos => $o) {
                $default = (int) ($o['default_qty'] ?? (! empty($o['default']) ? 1 : 0));
                $option = $group->options()->updateOrCreate(['name' => $o['name']], [
                    'price_delta' => $o['price'] ?? 0, 'is_default' => $default > 0, 'position' => $pos,
                    'default_qty' => $default, 'max_qty' => (int) ($o['max_qty'] ?? max(1, $default)),
                    'hide_if_default' => ! empty($o['hide_if_default']),
                    'ingredient_id' => isset($o['ingredient']) ? $ingredients[$o['ingredient']]->id : null,
                    'ingredient_qty' => $o['ingredient_qty'] ?? 1,
                ]);
                $blocks = [];
                foreach ($o['blocked_sizes'] ?? [] as $ref) {
                    [$scaleCode, $sizeName] = explode('/', $ref, 2);
                    $blocks[] = Size::whereHas('scale', fn ($q) => $q->where('code', $scaleCode))->where('name', $sizeName)->value('id');
                }
                DB::table('option_size_blocks')->where('modifier_option_id', $option->id)->delete();
                foreach (array_filter($blocks) as $sizeId) {
                    DB::table('option_size_blocks')->insert(['modifier_option_id' => $option->id, 'size_id' => $sizeId]);
                }
                $keep[] = $option->id;
            }
            $group->options()->whereNotIn('id', $keep)->delete();
            $out[$g['code']] = $group;
        }

        return $out + ModifierGroup::get()->keyBy('code')->all();
    }

    /** @return array<string, Item> keyed by sku */
    private function items(array $rows, array $lists, array $scales, array $groups, array $ingredients): array
    {
        $out = [];
        foreach ($rows as $r) {
            $scale = isset($r['size_scale']) ? $scales[$r['size_scale']] : null;
            $item = Item::updateOrCreate(['sku' => $r['sku']], [
                'name' => $r['name'],
                'icon' => $r['icon'] ?? null,
                'course' => $r['course'] ?? 'Main',
                'has_allergens' => ! empty($r['allergen']) || ! empty($r['allergens']),
                'allergens' => $r['allergens'] ?? null,
                'weight' => $r['weight'] ?? null,
                'description' => $r['description'] ?? null,
                'nutrition' => $r['nutrition'] ?? null,
                'size_scale_id' => $scale?->id,
                'is_active' => true,
                'is_weighed' => ! empty($r['weighed']),
                'adjust_weight_after_cook' => ! empty($r['adjust_weight']),
                'scheme_code' => $r['scheme'] ?? null,
                'production_place_id' => \App\Models\Catalog\ProductionPlace::named($r['production_place'] ?? null)?->id,
                'is_splittable' => ! empty($r['splittable']),
                'default_course_no' => isset($r['default_course'])
                    ? (is_int($r['default_course']) ? $r['default_course'] : array_search($r['default_course'], config('pos.courses.names'), true))
                    : null,
            ]);

            RecipeComponent::where('item_id', $item->id)->delete();
            foreach ($r['recipe'] ?? [] as $rc) {
                RecipeComponent::create(['item_id' => $item->id, 'ingredient_id' => $ingredients[$rc['ingredient']]->id, 'qty' => $rc['qty']]);
            }

            ItemPrice::where('item_id', $item->id)->delete();
            foreach ($r['prices'] as $listCode => $p) {
                if ($scale) {
                    foreach ($scale->sizes as $size) {
                        ItemPrice::create(['price_list_id' => $lists[$listCode]->id, 'item_id' => $item->id,
                            'size_id' => $size->id, 'price' => $p[$size->name]]);
                    }
                } else {
                    ItemPrice::create(['price_list_id' => $lists[$listCode]->id, 'item_id' => $item->id,
                        'size_id' => null, 'price' => $p]);
                }
            }

            $item->modifierGroups()->sync(
                collect($r['modifier_groups'] ?? [])->values()
                    ->mapWithKeys(fn ($code, $pos) => [$groups[$code]->id => ['position' => $pos]])->all()
            );
            $out[$r['sku']] = $item;
        }

        return $out + Item::get()->keyBy('sku')->all();
    }

    private function tree(array $nodes, array $items, bool $prune): void
    {
        $seen = [];
        CategoryItem::query()->delete();

        $walk = function (array $nodes, ?Category $parent) use (&$walk, $items, &$seen): void {
            $pos = 0;
            $itemPos = 0;
            foreach ($nodes as $n) {
                if (isset($n['item'])) {
                    CategoryItem::create(['category_id' => $parent?->id, 'item_id' => $items[$n['item']]->id, 'position' => $itemPos++]);
                    continue;
                }
                $cat = Category::updateOrCreate(['code' => $n['code']], [
                    'parent_id' => $parent?->id, 'name' => $n['name'], 'color' => $n['color'] ?? null,
                    'is_light' => ! empty($n['light']), 'position' => $pos++,
                ]);
                $seen[] = $cat->id;
                foreach ($n['items'] ?? [] as $i => $sku) {
                    CategoryItem::create(['category_id' => $cat->id, 'item_id' => $items[$sku]->id, 'position' => $i]);
                }
                $walk($n['children'] ?? [], $cat);
            }
        };
        $walk($nodes, null);

        if ($prune) {
            Category::whereNotIn('id', $seen)->delete();
        }
    }

    private function quickMenus(array $rows, array $items, bool $prune): void
    {
        $seen = [];
        foreach ($rows as $pos => $q) {
            $menu = QuickMenu::updateOrCreate(['code' => $q['code']], ['name' => $q['name'], 'position' => $pos]);
            $menu->items()->sync(
                collect($q['items'] ?? [])->values()
                    ->mapWithKeys(fn ($sku, $i) => [$items[$sku]->id => ['position' => $i]])->all()
            );
            $seen[] = $menu->id;
        }
        if ($prune) {
            QuickMenu::whereNotIn('id', $seen)->delete();
        }
    }
}

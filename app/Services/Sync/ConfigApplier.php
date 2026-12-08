<?php

namespace App\Services\Sync;

use App\Models\Catalog\ProductionPlace;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\PrinterRoute;
use App\Services\Devices\PrinterRouting;

use App\Models\Catalog\Category;
use App\Models\Catalog\CategoryItem;
use App\Models\Catalog\Item;
use App\Models\Catalog\ModifierGroup;
use App\Models\Catalog\QuickMenu;
use App\Models\Catalog\SizeScale;
use App\Models\Catalog\ItemPrice;
use App\Models\Catalog\PriceList;
use App\Models\DeletionReason;
use App\Models\HouseAccount;
use App\Models\PriceCategory;
use App\Models\RestaurantTable;
use App\Models\Section;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;

/** Writes the parts of a package that live in POS tables. Runtime-only parts are handled by SyncConfig. */
final class ConfigApplier
{
    /** @var array<string, bool> pictures that arrived in this package */
    private array $pictures = [];

    /** @return list<string> warnings: things in the package this POS cannot honour yet */
    public function apply(array $package): array
    {
        $warnings = [];
        $e = $package['entities'] ?? [];
        DB::transaction(function () use ($e, &$warnings) {
            foreach ($e['void_reason'] ?? [] as $i => $r) {
                $code = mb_substr(strtolower($r['code']), 0, 40);
                $d = $r['data'] ?? [];
                $existing = DeletionReason::find($code);
                $row = ['name' => mb_substr($r['name'], 0, 80), 'requires_comment' => (bool) ($d['requires_comment'] ?? false), 'writes_off_stock' => (bool) ($d['writes_off_stock'] ?? false),
                    'allow_house' => (bool) ($d['allow_house'] ?? false), 'allow_waiter' => (bool) ($d['allow_waiter'] ?? false), 'allow_employee' => (bool) ($d['allow_employee'] ?? false),
                    'position' => $existing?->position ?? (100 + $i), 'is_active' => (bool) ($r['is_active'] ?? true)];
                $existing ? $existing->update($row) : DeletionReason::create(['code' => $code] + $row);
            }
            foreach ($e['house_account'] ?? [] as $r) {
                $d = $r['data'] ?? [];
                $kind = in_array($d['kind'] ?? '', ['staff', 'complimentary', 'other'], true) ? $d['kind'] : 'other';
                $name = mb_substr($r['name'], 0, 100);
                $row = ['kind' => $kind, 'name' => $name, 'notes' => $d['notes'] ?? null, 'debt_limit' => isset($d['debt_limit']) ? (float) $d['debt_limit'] : null, 'is_active' => (bool) ($r['is_active'] ?? true)];
                $acct = HouseAccount::where('external_code', $r['code'])->first();
                if ($kind === 'staff') {
                    $who = trim((string) ($d['employee'] ?? $r['name']));
                    // The Back Office names the employee by number (EMP-00001); older packages used the POS name.
                    $emp = Staff::whereRaw('lower(external_code) = ?', [mb_strtolower($who)])->first()
                        ?? Staff::whereRaw('lower(name) = ?', [mb_strtolower($who)])->first();
                    if (! $emp) {
                        $warnings[] = "Staff account {$r['code']}: no employee \"".($d['employee'] ?? $r['name']).'" on this POS yet (staff sync first); it was not applied.';
                        continue;
                    }
                    $row['staff_id'] = $emp->id;
                    // An account this POS already kept for the employee is adopted, so its history and balance carry on.
                    $acct ??= HouseAccount::where('staff_id', $emp->id)->whereNull('external_code')->first();
                } else {
                    $acct ??= HouseAccount::where('name', $name)->where('kind', $kind)->whereNull('external_code')->first();
                }
                if ($acct) {
                    $acct->update($row + ['external_code' => $r['code']]);
                } else {
                    HouseAccount::create($row + ['external_code' => $r['code']]);
                }
            }
            array_push($warnings, ...$this->menuImages($e), ...$this->sizeScales($e), ...$this->productionPlaces($e), ...$this->devices($e), ...$this->modifierGroups($e), ...$this->catalog($e), ...$this->quickMenus($e), ...$this->quickPayments($e), ...$this->priceLists($e), ...$this->priceCategories($e), ...$this->priceOverrides($e), ...$this->pruneScalesAndGroups($e), ...$this->floor($e));
        });
        // Housekeeping: pictures no category or item uses any more.
        \App\Services\Look\MenuImages::prune(array_values(array_unique(array_merge(
            Category::whereNotNull('image_sha')->pluck('image_sha')->all(), Item::whereNotNull('image_sha')->pluck('image_sha')->all()))));
        foreach ($e['service_fee'] ?? [] as $f) {
            if (($f['is_active'] ?? false) && ($f['data']['mode'] ?? '') === 'fixed') {
                $warnings[] = "Service fee {$f['code']} is a fixed amount; this POS only supports percentage fees, so it is not applied.";
            }
        }
        foreach (collect($e['order_type'] ?? [])->where('is_active', true) as $t) {
            if ($t['data']['requires_table'] ?? false) {
                $warnings[] = "Order type {$t['code']}: \"Needs a table\" is not enforced by this POS version (orders are opened from the table, tab, take-out and delivery screens).";
            }
        }
        foreach (['exchange_rate'] as $later) {
            if (! empty($e[$later])) {
                $warnings[] = ucfirst(str_replace('_', ' ', $later)).' settings were received and stored; this POS version does not enforce them yet.';
            }
        }

        return $warnings;
    }

    /**
     * Price lists and their prices. The back office owns the lists it sends (matched on external_code) and replaces their prices each time;
     * lists made here are left alone. Items are matched by SKU and sizes by name within the item's size scale.
     *
     * @return list<string>
     */
    private function priceLists(array $e): array
    {
        $w = [];
        $defs = $e['price_list'] ?? [];
        if (! $defs) {
            return $w;
        }
        $lists = [];
        foreach ($defs as $r) {
            $d = $r['data'] ?? [];
            $days = array_values(array_filter(array_map('intval', array_filter(array_map('trim', explode(',', (string) ($d['days'] ?? ''))), 'strlen')), fn ($n) => $n >= 1 && $n <= 7));
            $time = fn ($v) => $v ? str_pad(substr((string) $v, 0, 5), 5, '0', STR_PAD_LEFT).':00' : null;
            $row = ['name' => mb_substr($r['name'], 0, 80), 'is_default' => (bool) ($d['is_default'] ?? false), 'priority' => (int) ($d['priority'] ?? 0),
                'days' => $days ?: null, 'starts_at' => $time($d['starts_at'] ?? null), 'ends_at' => $time($d['ends_at'] ?? null), 'is_active' => (bool) ($r['is_active'] ?? true),
                'effective_from' => ! empty($r['effective_from']) ? \Illuminate\Support\Carbon::parse($r['effective_from']) : null,
                'effective_to' => ! empty($r['effective_to']) ? \Illuminate\Support\Carbon::parse($r['effective_to']) : null];
            $list = PriceList::where('external_code', $r['code'])->first();
            if (! $list) {
                $code = mb_substr(strtolower($r['code']), 0, 40);
                if (PriceList::where('code', $code)->exists()) {
                    $code = mb_substr($code, 0, 33).'-bo'.substr(md5($r['code']), 0, 4);
                }
                $list = PriceList::create($row + ['code' => $code, 'external_code' => $r['code']]);
            } else {
                $list->update($row);
            }
            $lists[$r['code']] = $list;
        }
        // One default list: when the back office names one, it replaces any default made here.
        $bo = collect($lists)->first(fn ($l) => $l->is_default && $l->is_active);
        if ($bo && PriceList::where('is_default', true)->where('id', '!=', $bo->id)->whereNull('external_code')->exists()) {
            PriceList::where('is_default', true)->where('id', '!=', $bo->id)->whereNull('external_code')->update(['is_default' => false]);
            $w[] = "Price list \"{$bo->name}\" is now the default; the default list made on this POS was switched off as default.";
        }

        // Prices: replace what each owned list holds with what the package says.
        $byList = collect($e['list_price'] ?? [])->where('is_active', true)->groupBy(fn ($p) => $p['data']['price_list'] ?? '');
        $items = Item::get(['id', 'sku', 'size_scale_id'])->keyBy(fn ($i) => mb_strtolower($i->sku));
        $sizes = \Illuminate\Support\Facades\DB::table('sizes')->get()->groupBy('size_scale_id');
        $missing = [];
        foreach ($lists as $code => $list) {
            ItemPrice::where('price_list_id', $list->id)->delete();
            foreach ($byList[$code] ?? [] as $p) {
                $d = $p['data'];
                $item = $items[mb_strtolower((string) $d['sku'])] ?? null;
                if (! $item) {
                    $missing[$d['sku']] = true;
                    continue;
                }
                $sizeId = null;
                if (! empty($d['size'])) {
                    $size = collect($sizes[$item->size_scale_id] ?? [])->first(fn ($s) => mb_strtolower($s->name) === mb_strtolower($d['size']));
                    if (! $size) {
                        $missing[$d['sku'].' ('.$d['size'].')'] = true;
                        continue;
                    }
                    $sizeId = $size->id;
                }
                ItemPrice::updateOrCreate(['price_list_id' => $list->id, 'item_id' => $item->id, 'size_id' => $sizeId], ['price' => (float) $d['price']]);
            }
        }
        if ($missing) {
            $w[] = 'Prices skipped because the item or size is not on this POS: '.implode(', ', array_slice(array_keys($missing), 0, 15)).(count($missing) > 15 ? ' and '.(count($missing) - 15).' more' : '').'.';
        }

        return $w;
    }

    /**
     * Price categories (a name that puts an order on a price list). The back office owns the ones it sends; owned categories that are no
     * longer in the package are switched off. Which order types start on which category is read live from SyncConfig.
     *
     * @return list<string>
     */
    private function priceCategories(array $e): array
    {
        $w = [];
        $seen = [];
        foreach ($e['price_category'] ?? [] as $r) {
            $listCode = $r['data']['price_list'] ?? null;
            $list = $listCode ? PriceList::where('external_code', $listCode)->first() : null;
            if (! $list) {
                $w[] = "Price category {$r['code']} uses price list ".($listCode ?: '(none)').', which is not on this POS; it was not applied.';
                continue;
            }
            $row = ['name' => mb_substr($r['name'], 0, 80), 'price_list_id' => $list->id, 'is_active' => (bool) ($r['is_active'] ?? true)];
            $cat = PriceCategory::where('external_code', $r['code'])->first();
            if (! $cat) {
                $code = mb_substr(strtolower($r['code']), 0, 40);
                if (PriceCategory::where('code', $code)->exists()) {
                    $code = mb_substr($code, 0, 33).'-bo'.substr(md5($r['code']), 0, 4);
                }
                PriceCategory::create($row + ['code' => $code, 'external_code' => $r['code']]);
            } else {
                $cat->update($row);
            }
            $seen[] = $r['code'];
        }
        if (isset($e['price_category'])) {
            PriceCategory::whereNotNull('external_code')->whereNotIn('external_code', $seen)->update(['is_active' => false]);
        }

        return $w;
    }

    /**
     * The menu: the category tree and the items in it. The back office owns what it sends (matched on external_code). A category or item that
     * already exists here under the same code / SKU is adopted, so its history carries on. Owned categories the package no longer lists are
     * removed from the menu; owned items it no longer lists are switched off (orders keep pointing at them). Anything made on this POS and
     * never adopted is left alone and keeps selling, and is counted in the warnings so it can be brought across or retired.
     *
     * @return list<string>
     */
    private function catalog(array $e): array
    {
        $w = [];
        if (empty($e['category']) && empty($e['item'])) {
            return $w;   // the back office has no menu yet: this POS keeps its own
        }
        $active = collect($e['category'] ?? [])->where('is_active', true)->keyBy('code');
        $map = [];
        $pending = $active->all();
        for ($pass = 0; $pass < 12 && $pending; $pass++) {   // parents before children, however deep
            foreach ($pending as $code => $r) {
                $parent = $r['data']['parent'] ?? null;
                if ($parent && ! isset($map[$parent])) {
                    if (! isset($active[$parent])) {
                        $w[] = "Category {$r['name']} sits under $parent, which is not an active category; it was not applied.";
                        unset($pending[$code]);
                    }
                    continue;
                }
                $d = $r['data'] ?? [];
                $row = ['parent_id' => $parent ? $map[$parent]->id : null, 'name' => mb_substr($r['name'], 0, 80), 'color' => ! empty($d['color']) ? mb_substr((string) $d['color'], 0, 9) : null,
                    'is_light' => (bool) ($d['is_light'] ?? false), 'position' => (int) ($d['position'] ?? 0),
                    'image_sha' => $this->pictureFor($d['image'] ?? null, "Category {$r['name']}", $w), 'exempt_taxes' => self::codes($d['exempt_taxes'] ?? null)];
                $cat = Category::where('external_code', $code)->first() ?? Category::whereNull('external_code')->where('code', mb_strtolower($code))->first();
                if ($cat) {
                    $cat->update($row + ['external_code' => $code]);
                } else {
                    $local = mb_substr(mb_strtolower($code), 0, 40);
                    if (Category::where('code', $local)->exists()) {
                        $local = mb_substr($local, 0, 33).'-bo'.substr(md5($code), 0, 4);
                    }
                    $cat = Category::create($row + ['code' => $local, 'external_code' => $code]);
                }
                $map[$code] = $cat;
                unset($pending[$code]);
            }
        }
        foreach ($pending as $r) {
            $w[] = "Category {$r['name']} could not be placed in the tree; it was not applied.";
        }
        Category::whereNotNull('external_code')->whereNotIn('external_code', array_keys($map))->get()->each->delete();

        $scales = $this->byCode(SizeScale::get());
        $groups = $this->byCode(ModifierGroup::get());
        $courses = config('pos.courses.names', []);
        $off = collect($e['item_availability'] ?? [])->where('is_active', true)->filter(fn ($r) => ! ($r['data']['available'] ?? true))->pluck('data.item')->flip()->all();   // not sold at this site
        $owned = [];
        $missing = [];
        $places = \App\Models\Catalog\ProductionPlace::whereNotNull('external_code')->pluck('id', 'external_code')->all();
        foreach (collect($e['item'] ?? [])->where('is_active', true) as $r) {
            $d = $r['data'] ?? [];
            $code = $r['code'];
            $item = Item::where('external_code', $code)->first() ?? Item::whereRaw('lower(sku) = ?', [mb_strtolower($code)])->first();
            $name = mb_substr($r['name'], 0, 120);
            if (Item::where('name', $name)->when($item, fn ($q) => $q->where('id', '!=', $item->id))->exists()) {
                $w[] = "Item $code ($name): another item here already has that name; it was not applied.";
                continue;
            }
            $allergens = array_values(array_filter(array_map('trim', explode(',', (string) ($d['allergens'] ?? '')))));
            $course = (string) ($d['course'] ?? 'Main');
            $row = ['name' => $name, 'icon' => ! empty($d['icon']) ? mb_substr((string) $d['icon'], 0, 30) : null, 'course' => $course, 'default_course_no' => ($n = array_search($course, $courses, true)) === false ? null : $n,
                'has_allergens' => (bool) $allergens, 'allergens' => $allergens ?: null, 'description' => $d['description'] ?? null, 'is_active' => ! isset($off[$code]),
                'recipe_cook_sec' => ! empty($d['cook_minutes']) ? min(86400, (int) $d['cook_minutes'] * 60) : null, 'recipe_cook_peak_sec' => ! empty($d['cook_minutes_peak']) ? min(86400, (int) $d['cook_minutes_peak'] * 60) : null,
                'is_weighed' => (bool) ($d['is_weighed'] ?? false), 'is_splittable' => (bool) ($d['is_splittable'] ?? false),
                'exempt_taxes' => self::codes($d['exempt_taxes'] ?? null), 'own_tax_only' => (bool) ($d['own_tax_only'] ?? false),
                'color' => ! empty($d['color']) && preg_match('/^#[0-9a-f]{6}$/', (string) $d['color']) ? $d['color'] : null, 'image_sha' => $this->pictureFor($d['image'] ?? null, "Item $code", $w),
                'weight_portions' => ($pw = array_values(array_unique(array_filter(array_map(fn ($g) => (int) trim($g), explode(',', (string) ($d['weight_portions'] ?? ''))), fn ($g) => $g >= 1 && $g <= 20000)))) && ! empty($d['is_weighed']) ? $pw : null];
            if (! empty($e['production_place'])) {   // the Back Office decides where every item is made; none chosen = no place
                $pc = (string) ($d['production_place'] ?? '');
                $row['production_place_id'] = $pc !== '' ? ($places[$pc] ?? null) : null;
                $pc !== '' && ! isset($places[$pc]) && $w[] = "Item $code is made at $pc, which is not an active production place; it has no place.";
            }
            if (! empty($d['size_scale'])) {
                if ($sc = $scales[$d['size_scale']] ?? $scales[mb_strtolower((string) $d['size_scale'])] ?? null) {
                    $row['size_scale_id'] = $sc->id;
                } else {
                    $w[] = "Item $code: size scale {$d['size_scale']} does not exist on this POS; sizes were left as they were.";
                }
            }
            if (! empty($d['barcode'])) {
                if (Item::where('barcode', $d['barcode'])->when($item, fn ($q) => $q->where('id', '!=', $item->id))->exists()) {
                    $w[] = "Item $code: barcode {$d['barcode']} belongs to another item here; the barcode was not applied.";
                } else {
                    $row['barcode'] = mb_substr((string) $d['barcode'], 0, 40);
                }
            }
            $item = $item ? tap($item)->update($row + ['external_code' => $code]) : Item::create($row + ['sku' => mb_substr(mb_strtolower($code), 0, 60), 'external_code' => $code]);

            $wanted = is_array($d['modifier_groups'] ?? null) ? $d['modifier_groups'] : explode(',', (string) ($d['modifier_groups'] ?? ''));
            $wanted = array_values(array_filter(array_map(fn ($x) => trim((string) $x), $wanted), fn ($x) => $x !== ''));
            if ($wanted) {
                $sync = [];
                foreach ($wanted as $pos => $gc) {
                    if ($g = $groups[$gc] ?? $groups[mb_strtolower($gc)] ?? null) {
                        $sync[$g->id] = ['position' => $pos];
                    } else {
                        $missing[$gc] = true;
                    }
                }
                $item->modifierGroups()->sync($sync);
            }
            $owned[$code] = [$item, (array) ($d['categories'] ?? []), (int) ($d['position'] ?? 0)];
        }
        // Where each owned item is listed: rebuilt from the package every time.
        if ($owned) {
            CategoryItem::whereIn('item_id', collect($owned)->map(fn ($o) => $o[0]->id)->all())->delete();
        }
        foreach ($owned as $code => [$item, $cats, $pos]) {
            $placed = 0;
            foreach ($cats as $cc) {
                if (isset($map[$cc])) {
                    CategoryItem::create(['category_id' => $map[$cc]->id, 'item_id' => $item->id, 'position' => $pos]);
                    $placed++;
                } else {
                    $w[] = "Item $code is listed in category $cc, which is not on this POS.";
                }
            }
            if (! $placed && ! $cats) {
                CategoryItem::create(['category_id' => null, 'item_id' => $item->id, 'position' => $pos]);
            }
        }
        if ($missing) {
            $w[] = 'Modifier groups not on this POS: '.implode(', ', array_keys($missing)).'.';
        }
        Item::whereNotNull('external_code')->whereNotIn('external_code', array_keys($owned))->update(['is_active' => false]);
        $local = Item::whereNull('external_code')->where('is_active', true)->count();
        if ($local > 0) {
            $w[] = "$local item(s) on this POS are not in the Back Office. They keep selling until you add them there (sync:export-catalog then Import) or switch them off.";
        }

        return $w;
    }

    /**
     * Production places (Kitchen, Bar, Barista, Bakery…) come from the Back Office and decide where a ticket prints and which kitchen-display
     * station shows it. Matched on the Back Office code; places the Back Office no longer sends are switched off, never deleted.
     *
     * @return list<string>
     */
    /**
     * Devices and what prints where, from the Back Office. Matched on the Back Office code (a till's own device with the same serial, or the same name and
     * address, is adopted rather than doubled). A device that belongs to another till is skipped. Nothing here is announced back to the Back Office.
     *
     * @return list<string>
     */
    private function devices(array $e): array
    {
        if (empty($e['device']) && empty($e['place_setup'])) {
            return [];
        }
        $w = [];
        DeviceSync::quietly(function () use ($e, &$w) {
            $here = (string) config('pos.sync.terminal');
            $roles = config('pos.devices.roles', []);
            $local = [];
            foreach ($e['device'] ?? [] as $r) {
                $d = $r['data'] ?? [];
                $code = (string) $r['code'];
                if (! empty($d['terminal']) && mb_strtolower((string) $d['terminal']) !== mb_strtolower($here)) {
                    continue;
                }
                $dev = Device::where('external_code', $code)->first();
                if (! $dev && ($d['serial'] ?? '') !== '') {
                    $dev = Device::whereNull('external_code')->where('serial', $d['serial'])->first();
                }
                $dev ??= Device::whereNull('external_code')->where('type', (string) ($d['type'] ?? ''))->whereRaw('lower(name) = ?', [mb_strtolower((string) $r['name'])])->first();
                if (! ($r['is_active'] ?? true)) {   // retired in the Back Office: gone here too
                    if ($dev) {
                        DeviceAssignment::where('device_id', $dev->id)->delete();
                        PrinterRoute::where('device_id', $dev->id)->delete();
                        $dev->delete();
                    }
                    continue;
                }
                $type = (string) ($d['type'] ?? 'printer');
                if (! isset(Device::TYPES[$type])) {
                    $w[] = "Device {$r['name']}: unknown type $type; skipped.";
                    continue;
                }
                if (($d['serial'] ?? '') !== '' && Device::where('serial', $d['serial'])->when($dev, fn ($q) => $q->where('id', '!=', $dev->id))->exists()) {
                    $w[] = "Device {$r['name']}: another device here already has serial {$d['serial']}; skipped.";
                    continue;
                }
                $driver = (string) ($d['driver'] ?? ($type === 'printer' ? 'escpos-network' : 'generic'));
                $settings = array_filter(['paper_chars' => isset($d['paper_chars']) ? max(24, min(80, (int) $d['paper_chars'])) : null, 'drawer_pin' => $d['drawer_pin'] ?? null, 'queue' => $driver === 'cups' ? ($d['queue'] ?? null) : null,
                    'note' => $d['note'] ?? null], fn ($v) => $v !== null && $v !== '');
                $row = ['name' => mb_substr((string) $r['name'], 0, 80), 'type' => $type, 'driver' => $driver, 'host' => ($d['host'] ?? '') !== '' ? $d['host'] : null,
                    'port' => isset($d['port']) ? (int) $d['port'] : ($type === 'printer' && ! in_array($driver, ['cups', 'file'], true) ? 9100 : null), 'serial' => ($d['serial'] ?? '') !== '' ? $d['serial'] : null,
                    'settings' => array_merge((array) ($dev?->settings ?? []), $settings), 'enabled' => true, 'external_code' => $code, 'terminal_code' => ! empty($d['terminal']) ? $d['terminal'] : null];
                if ($dev) {
                    $dev->update($row);
                } else {
                    $dev = Device::create($row + ['heartbeat_token' => \Illuminate\Support\Str::random(40)]);
                }
                $local[$code] = $dev;
                // The jobs the Back Office gives it; jobs it no longer lists are taken off it.
                $mine = array_values(array_filter((array) ($d['roles'] ?? []), fn ($role) => isset($roles[$role]) && in_array($type, $roles[$role]['types'], true)));
                DeviceAssignment::where('device_id', $dev->id)->whereNotIn('role', $mine)->delete();
                foreach ($mine as $role) {
                    DeviceAssignment::updateOrCreate(['role' => $role], ['device_id' => $dev->id]);
                }
            }
            $byCode = $local + Device::whereNotNull('external_code')->get()->keyBy('external_code')->all();
            foreach ($e['place_setup'] ?? [] as $r) {
                $d = $r['data'] ?? [];
                $target = ($d['target'] ?? '') === 'place'
                    ? (($pl = ProductionPlace::where('external_code', (string) ($d['place'] ?? ''))->first()) ? 'place:'.$pl->id : null)
                    : (in_array($d['target'] ?? '', ['kitchen', 'receipt'], true) ? $d['target'] : null);
                if (! $target) {
                    $w[] = "Production place setup {$r['name']} is for a place this till does not have; skipped.";
                    continue;
                }
                if (! ($r['is_active'] ?? true)) {
                    PrinterRoute::where('target', $target)->delete();
                    continue;
                }
                $id = fn ($c) => $c && isset($byCode[$c]) ? (int) $byCode[$c]->id : null;
                PrinterRouting::save($target, $id($d['printer'] ?? null), array_values(array_filter(array_map($id, (array) ($d['printer_duplicates'] ?? [])))), $id($d['backup_printer'] ?? null), false);
            }
        });

        return $w;
    }

    private function productionPlaces(array $e): array
    {
        if (empty($e['production_place'])) {
            return [];
        }
        $seen = [];
        foreach ($e['production_place'] as $r) {
            $d = $r['data'] ?? [];
            $code = (string) $r['code'];
            $row = ['name' => mb_substr((string) $r['name'], 0, 80), 'capacity' => max(1, min(50, (int) ($d['capacity'] ?? 2))), 'kds_station' => (bool) ($d['kds_station'] ?? false), 'is_active' => (bool) ($r['is_active'] ?? true)];
            // A place this POS already made by name (from an import) is adopted rather than doubled.
            $place = \App\Models\Catalog\ProductionPlace::where('external_code', $code)->first()
                ?? \App\Models\Catalog\ProductionPlace::whereNull('external_code')->whereRaw('lower(name) = ?', [mb_strtolower($row['name'])])->first();
            if ($place) {
                $place->update($row + ['external_code' => $code]);
            } else {
                $local = mb_substr(\Illuminate\Support\Str::slug($code) ?: 'place', 0, 40);
                \App\Models\Catalog\ProductionPlace::where('code', $local)->exists() && $local = mb_substr($local, 0, 33).'-bo'.substr(md5($code), 0, 4);
                $place = \App\Models\Catalog\ProductionPlace::create($row + ['code' => $local, 'external_code' => $code]);
            }
            $seen[] = $code;
        }
        \App\Models\Catalog\ProductionPlace::whereNotNull('external_code')->whereNotIn('external_code', $seen)->update(['is_active' => false]);

        return [];
    }

    /** Pictures the package carries are written to disk once each; pictures nothing refers to are removed. @return list<string> */
    private function menuImages(array $e): array
    {
        $w = [];
        $this->pictures = [];
        foreach ($e['menu_image'] ?? [] as $r) {
            if (! \App\Services\Look\MenuImages::storeDataUri((string) $r['code'], (string) ($r['data']['image'] ?? ''))) {
                $w[] = 'A menu picture in the package was not valid and was skipped.';
                continue;
            }
            $this->pictures[(string) $r['code']] = true;
        }

        return array_values(array_unique($w));
    }

    /** The hash of a picture this POS now holds, or null (with a warning) when the package did not carry it. */
    private function pictureFor(mixed $sha, string $what, array &$w): ?string
    {
        if (! is_string($sha) || $sha === '') {
            return null;
        }
        if (! isset($this->pictures[$sha]) && ! \App\Services\Look\MenuImages::exists($sha)) {
            $w[] = "$what: its picture was not in the package, so it shows without one.";

            return null;
        }

        return $sha;
    }

    /**
     * Quick payment buttons on the order screen (at most 6): a payment method, optionally with a cash amount handed over, and colours.
     *
     * @return list<string>
     */
    private function quickPayments(array $e): array
    {
        $w = [];
        $out = [];
        foreach (collect($e['quick_payment'] ?? [])->where('is_active', true)->sortBy(fn ($r) => sprintf('%05d|%s', (int) ($r['data']['position'] ?? 0), $r['code']))->values() as $r) {
            if (count($out) >= 6) {
                $w[] = "Quick payment {$r['name']} was left out: the till shows at most 6.";
                continue;
            }
            $d = $r['data'] ?? [];
            $hex = fn ($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : null;
            $out[] = ['name' => mb_substr($r['name'], 0, 24), 'method' => (string) ($d['method'] ?? 'cash'), 'amount' => isset($d['amount']) && is_numeric($d['amount']) && (float) $d['amount'] > 0 ? (float) $d['amount'] : null,
                'background' => $hex($d['background'] ?? null), 'foreground' => $hex($d['foreground'] ?? null)];
        }
        \App\Services\Sync\SyncState::put('quick_payments', $out);

        return $w;
    }

    /**
     * Quick menus (the tabs at the side of the order screen). Once the back office defines any, those are the only ones: tabs made
     * here are removed so the till and the back office agree. Items are matched by SKU; an item that is not on this POS is skipped with a warning.
     *
     * @return list<string>
     */
    private function quickMenus(array $e): array
    {
        $w = [];
        $rows = collect($e['quick_menu'] ?? [])->where('is_active', true)->sortBy(fn ($r) => sprintf('%05d|%s', (int) ($r['data']['position'] ?? 0), $r['code']))->values();
        if ($rows->isEmpty()) {
            QuickMenu::whereNotNull('external_code')->get()->each->delete();   // the back office took its tabs away

            return $w;
        }
        $keep = [];
        foreach ($rows as $i => $r) {
            $local = mb_substr(mb_strtolower($r['code']), 0, 40);
            $menu = QuickMenu::where('external_code', $r['code'])->first() ?? QuickMenu::where('code', $local)->first();
            $days = array_values(array_intersect(array_map('strtoupper', (array) ($r['data']['weekdays'] ?? [])), ['MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN']));
            $row = ['name' => mb_substr($r['name'], 0, 60), 'position' => $i, 'external_code' => $r['code'], 'weekdays' => $days ?: null];
            $menu ? $menu->update($row) : ($menu = QuickMenu::create($row + ['code' => $local]));
            $keep[] = $menu->id;
            $sync = [];
            foreach ((array) ($r['data']['items'] ?? []) as $pos => $code) {
                $item = Item::where('external_code', $code)->first() ?? Item::whereRaw('lower(sku) = ?', [mb_strtolower((string) $code)])->first();
                if ($item) {
                    $sync[$item->id] = ['position' => $pos];
                } else {
                    $w[] = "Quick menu {$r['name']}: item $code is not on this POS and was left out.";
                }
            }
            $menu->items()->sync($sync);
        }
        QuickMenu::whereNotIn('id', $keep)->get()->each->delete();   // the back office's tabs are the only ones now
        return $w;
    }

    /** Records of a table the back office may own, found by its code as sent (external_code) or, for records made here, by the lower-case POS code. */
    private function byCode($rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[mb_strtolower($r->code)] = $r;
        }
        foreach ($rows as $r) {
            if ($r->external_code) {
                $out[$r->external_code] = $r;
            }
        }

        return $out;
    }

    /** One size per line; a trailing * marks the default. @return list<array{name: string, default: bool}> */
    public static function parseSizes(?string $text): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
            $line = trim($line);
            $def = str_ends_with($line, '*');
            $name = trim(mb_substr($def ? substr($line, 0, -1) : $line, 0, 40));
            if ($name !== '' && ! isset($out[mb_strtolower($name)])) {
                $out[mb_strtolower($name)] = ['name' => $name, 'default' => $def];
            }
        }

        return array_values($out);
    }

    /** One option per line: Name | extra price | default. @return list<array{name: string, price: float, default: bool}> */
    public static function parseOptions(?string $text): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
            $parts = array_map('trim', explode('|', $line));
            $name = mb_substr($parts[0], 0, 80);
            if ($name === '' || isset($out[mb_strtolower($name)])) {
                continue;
            }
            $out[mb_strtolower($name)] = ['name' => $name, 'price' => is_numeric($parts[1] ?? null) ? round((float) $parts[1], 2) : 0.0,
                'default' => in_array(mb_strtolower($parts[2] ?? ''), ['default', '*', 'yes'], true), 'place' => ($parts[3] ?? '') !== '' ? $parts[3] : null];
        }

        return array_values($out);
    }

    /**
     * Size scales from the back office. Sizes are matched by name inside the scale (so their prices stay), added when new and removed when
     * dropped. A scale this POS already had under the same code is adopted.
     *
     * @return list<string>
     */
    private function sizeScales(array $e): array
    {
        $w = [];
        if (empty($e['size_scale'])) {
            return $w;
        }
        foreach (collect($e['size_scale'])->where('is_active', true) as $r) {
            $code = $r['code'];
            $scale = SizeScale::where('external_code', $code)->first() ?? SizeScale::whereNull('external_code')->where('code', mb_strtolower($code))->first();
            $row = ['name' => mb_substr($r['name'], 0, 80), 'external_code' => $code];
            if ($scale) {
                $scale->update($row);
            } else {
                $local = mb_substr(mb_strtolower($code), 0, 40);
                if (SizeScale::where('code', $local)->exists()) {
                    $local = mb_substr($local, 0, 33).'-bo'.substr(md5($code), 0, 4);
                }
                $scale = SizeScale::create($row + ['code' => $local]);
            }
            $sizes = self::parseSizes($r['data']['sizes'] ?? '');
            if (! $sizes) {
                $w[] = "Size scale {$r['name']} has no sizes; its existing sizes were left as they are.";
                continue;
            }
            $have = DB::table('sizes')->where('size_scale_id', $scale->id)->get()->keyBy(fn ($s) => mb_strtolower($s->name));
            $keep = [];
            $hasDefault = collect($sizes)->contains('default', true);
            foreach ($sizes as $pos => $s) {
                $vals = ['position' => $pos, 'is_default' => $hasDefault ? $s['default'] : $pos === 0];
                $k = mb_strtolower($s['name']);
                if ($old = $have[$k] ?? null) {
                    DB::table('sizes')->where('id', $old->id)->update($vals + ['name' => $s['name']]);
                    $keep[] = $old->id;
                } else {
                    $keep[] = DB::table('sizes')->insertGetId($vals + ['size_scale_id' => $scale->id, 'name' => $s['name']]);
                }
            }
            DB::table('sizes')->where('size_scale_id', $scale->id)->whereNotIn('id', $keep)->delete();   // their prices go with them
        }
        return $w;
    }

    /**
     * Modifier groups and their options from the back office. Options are matched by name, so stock links and quantity limits set on the POS
     * survive; options dropped from the list are removed.
     *
     * @return list<string>
     */
    private function modifierGroups(array $e): array
    {
        $w = [];
        if (empty($e['modifier_group'])) {
            return $w;
        }
        foreach (collect($e['modifier_group'])->where('is_active', true) as $r) {
            $code = $r['code'];
            $d = $r['data'] ?? [];
            $group = ModifierGroup::where('external_code', $code)->first() ?? ModifierGroup::whereNull('external_code')->where('code', mb_strtolower($code))->first();
            $min = max(0, (int) ($d['min_select'] ?? 0));
            $max = isset($d['max_select']) && $d['max_select'] !== '' ? max($min, (int) $d['max_select']) : null;
            // Where the options are made: with the main item (same place, same ticket), or at a production place of their own (their own line on that place's ticket).
            $own = ($d['production_mode'] ?? (! empty($d['cook_separately']) ? 'own_place' : 'with_item')) === 'own_place';
            $place = $own && ! empty($d['production_place']) ? \App\Models\Catalog\ProductionPlace::where('external_code', (string) $d['production_place'])->first() : null;
            $own && ! $place && $w[] = "Modifier group {$r['name']} is made at a production place this till does not have; its options go with the main item.";
            $row = ['title' => mb_substr($r['name'], 0, 80), 'min_select' => $min, 'max_select' => $max, 'is_optional_for_all' => (bool) ($d['is_optional_for_all'] ?? false), 'external_code' => $code,
                'cook_together' => ! $place, 'production_place_id' => $place?->id, 'cooking_type' => $place ? mb_substr($place->name, 0, 30) : null];
            if ($group) {
                $group->update($row);
            } else {
                $local = mb_substr(mb_strtolower($code), 0, 40);
                if (ModifierGroup::where('code', $local)->exists()) {
                    $local = mb_substr($local, 0, 33).'-bo'.substr(md5($code), 0, 4);
                }
                $group = ModifierGroup::create($row + ['code' => $local]);
            }
            $options = self::parseOptions($d['options'] ?? '');
            if (! $options) {
                $w[] = "Modifier group {$r['name']} has no options; its existing options were left as they are.";
                continue;
            }
            $have = DB::table('modifier_options')->where('modifier_group_id', $group->id)->get()->keyBy(fn ($o) => mb_strtolower($o->name));
            $keep = [];
            foreach ($options as $pos => $o) {
                $oplace = $o['place'] ? \App\Models\Catalog\ProductionPlace::where('external_code', $o['place'])->first() : null;
                $o['place'] && ! $oplace && $w[] = "Option {$o['name']} of {$r['name']} is made at production place {$o['place']}, which this till does not have; it goes with its group.";
                $vals = ['name' => $o['name'], 'price_delta' => $o['price'], 'is_default' => $o['default'], 'position' => $pos, 'production_place_id' => $oplace?->id];
                if ($old = $have[mb_strtolower($o['name'])] ?? null) {
                    DB::table('modifier_options')->where('id', $old->id)->update($vals + ($o['default'] && (int) $old->default_qty < 1 ? ['default_qty' => 1] : []));
                    $keep[] = $old->id;
                } else {
                    $keep[] = DB::table('modifier_options')->insertGetId($vals + ['modifier_group_id' => $group->id, 'default_qty' => $o['default'] ? 1 : 0]);
                }
            }
            DB::table('modifier_options')->where('modifier_group_id', $group->id)->whereNotIn('id', $keep)->delete();
        }
        return $w;
    }

    /**
     * Prices this site sets for itself. An override replaces the item's price on every Back Office price list here (all sizes when none is named),
     * and is re-applied with every package, so retiring it brings the list price back. Lists made on this POS are never touched.
     *
     * @return list<string>
     */
    private function priceOverrides(array $e): array
    {
        $w = [];
        $rows = collect($e['price_override'] ?? [])->where('is_active', true);
        if ($rows->isEmpty()) {
            return $w;
        }
        $lists = PriceList::whereNotNull('external_code')->where('is_active', true)->get();
        if ($lists->isEmpty()) {
            return ['Price overrides were received but this POS has no Back Office price list to apply them to.'];
        }
        $items = Item::get(['id', 'sku', 'size_scale_id'])->keyBy(fn ($i) => mb_strtolower($i->sku));
        $sizes = \Illuminate\Support\Facades\DB::table('sizes')->get()->groupBy('size_scale_id');
        $skipped = [];
        foreach ($rows as $r) {
            $d = $r['data'];
            $item = $items[mb_strtolower((string) ($d['item'] ?? ''))] ?? null;
            if (! $item) {
                $skipped[] = $d['item'] ?? '?';
                continue;
            }
            $scaleSizes = collect($sizes[$item->size_scale_id] ?? []);
            if (! empty($d['size'])) {
                $size = $scaleSizes->first(fn ($s) => mb_strtolower($s->name) === mb_strtolower((string) $d['size']));
                if (! $size) {
                    $skipped[] = $d['item'].' ('.$d['size'].')';
                    continue;
                }
                $targets = [$size->id];
            } else {
                $targets = $scaleSizes->isNotEmpty() ? $scaleSizes->pluck('id')->all() : [null];
            }
            foreach ($lists as $list) {
                foreach ($targets as $sid) {
                    ItemPrice::updateOrCreate(['price_list_id' => $list->id, 'item_id' => $item->id, 'size_id' => $sid], ['price' => (float) $d['price']]);
                }
            }
        }
        if ($skipped) {
            $w[] = 'Price overrides skipped because the item or size is not on this POS: '.implode(', ', array_slice(array_unique($skipped), 0, 15)).'.';
        }

        return $w;
    }

    /** Scales and groups that left the package go too, unless an item here still uses them (checked after items were re-pointed). @return list<string> */
    private function pruneScalesAndGroups(array $e): array
    {
        $w = [];
        if (! empty($e['size_scale'])) {
            $live = collect($e['size_scale'])->where('is_active', true)->pluck('code')->all();
            foreach (SizeScale::whereNotNull('external_code')->whereNotIn('external_code', $live)->get() as $gone) {
                if (Item::where('size_scale_id', $gone->id)->exists()) {
                    $w[] = "Size scale {$gone->name} was removed in the Back Office but items here still use it; it was kept.";
                } else {
                    $gone->delete();
                }
            }
        }
        if (! empty($e['modifier_group'])) {
            $live = collect($e['modifier_group'])->where('is_active', true)->pluck('code')->all();
            foreach (ModifierGroup::whereNotNull('external_code')->whereNotIn('external_code', $live)->get() as $gone) {
                if (DB::table('item_modifier_groups')->where('modifier_group_id', $gone->id)->exists()) {
                    $w[] = "Modifier group {$gone->title} was removed in the Back Office but items here still use it; it was kept.";
                } else {
                    $gone->delete();
                }
            }
        }

        return $w;
    }

    /**
     * Floor sections and table numbering. Each active row names a section and a numbered run of tables (prefix + number). Tables
     * missing from the run are created; existing ones are never moved, renamed or deleted, so open orders are never touched.
     *
     * @return list<string>
     */
    private function floor(array $e): array
    {
        $w = [];
        foreach (collect($e['floor_section'] ?? [])->where('is_active', true) as $r) {
            $d = $r['data'] ?? [];
            $name = mb_substr(trim((string) $r['name']), 0, 100);
            $section = Section::where('external_code', $r['code'])->first() ?? Section::whereNull('external_code')->where('name', $name)->first();
            $fields = ['name' => $name, 'external_code' => $r['code']];
            foreach (['flag_minutes', 'urgent_minutes'] as $k) {
                if (isset($d[$k]) && $d[$k] !== '') {
                    $fields[$k] = (int) $d[$k];
                }
            }
            if ($section) {
                $section->update($fields);
            } else {
                $section = Section::create($fields + ['sort_order' => (int) Section::max('sort_order') + 1]);
            }
            $labels = \App\Services\Sync\FloorNumbering::labels($d);
            $have = RestaurantTable::where('section_id', $section->id)->pluck('label')->map(fn ($l) => mb_strtolower($l))->all();
            $n = count($have);
            $created = 0;
            foreach ($labels as $label) {
                if (in_array(mb_strtolower($label), $have, true)) {
                    continue;
                }
                if (RestaurantTable::whereRaw('lower(label) = ?', [mb_strtolower($label)])->exists()) {
                    $w[] = "Table $label ({$r['code']}) already exists in another section on this POS; it was not created again.";
                    continue;
                }
                RestaurantTable::create(['section_id' => $section->id, 'label' => $label, 'shape' => $d['shape'] ?? 'square',
                    'pos_x' => 10 + ($n % 6) * 16, 'pos_y' => min(95, 15 + intdiv($n, 6) * 18), 'seats' => max(1, (int) ($d['seats'] ?? 2))]);
                $n++;
                $created++;
            }
            // The Back Office owns the tables: seats and shape follow it, and a table that left the run is removed unless it has history.
            RestaurantTable::where('section_id', $section->id)->whereIn('label', $labels)->update(['seats' => max(1, (int) ($d['seats'] ?? 2)), 'shape' => $d['shape'] ?? 'square']);
            $kept = 0;
            foreach (RestaurantTable::where('section_id', $section->id)->get()->filter(fn ($t) => ! in_array($t->label, $labels, true)) as $t) {
                $used = \Illuminate\Support\Facades\DB::table('order_tables')->where('table_id', $t->id)->exists() || \Illuminate\Support\Facades\DB::table('orders')->where('table_id', $t->id)->exists();
                if ($used) { $kept++; continue; }
                try { $t->delete(); } catch (\Throwable $x) { $kept++; }
            }
            if ($kept > 0) {
                $w[] = "Section {$r['name']}: $kept table(s) outside the numbering run have order history, so they were kept.";
            }
        }

        return $w;
    }

    /** A multiselect of codes as the Back Office sends it (a list or comma-separated text) -> a clean list, or null when empty. @return list<string>|null */
    private static function codes(mixed $v): ?array
    {
        $v = is_array($v) ? $v : explode(',', (string) $v);
        $v = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim((string) $x), 0, 40), $v), fn ($x) => $x !== '')));

        return $v ?: null;
    }
}

<?php

namespace App\Services\Orders;

use App\Exceptions\ApiException;
use App\Models\Catalog\Ingredient;
use App\Models\Catalog\Item;
use App\Models\Catalog\ModifierGroup;
use App\Models\Catalog\ModifierOption;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules for entering one line: modifier counts and limits, weighed quantities,
 * courses. Pure rules plus row writing; OrderService decides when to call them.
 *
 * Modifier rows are stored as differences from the recipe: an option left at
 * its default quantity has no row, "no onion" is a row with qty 0, a double
 * patty is a row with qty 2 (default_qty 1 is snapshotted so the charge is
 * the extra unit only).
 */
class ItemEntry
{
    private ?Collection $optionalForAll = null;

    /**
     * Groups an item offers: its own, plus every "optional for all" group when
     * the item is something that has a recipe or modifiers at all (so gift
     * cards and fees don't offer "No salt").
     *
     * @return Collection<int, ModifierGroup>
     */
    public function groups(Item ...$items): Collection
    {
        $out = collect();
        foreach ($items as $item) {
            foreach ($item->modifierGroups as $g) {
                $out->put($g->id, $g);
            }
        }
        $preparable = collect($items)->contains(fn (Item $i) => $i->modifierGroups->isNotEmpty() || $i->recipe->isNotEmpty());
        if ($preparable) {
            $this->optionalForAll ??= ModifierGroup::with('options')->where('is_optional_for_all', true)->orderBy('id')->get();
            foreach ($this->optionalForAll as $g) {
                $out->put($g->id, $g);
            }
        }

        return $out;
    }

    /**
     * Validates the requested modifier quantities and returns the rows to store.
     * Options not mentioned keep their default quantity.
     *
     * @param  Collection<int, ModifierGroup>  $groups
     * @param  array{modifiers?: array<int, array{option_id:int, qty?:int, half?:int}>, modifier_option_ids?: int[]}  $in
     * @return array<int, array{option: ModifierOption, qty: int, half: int, default: int}>
     */
    public function resolve(Collection $groups, array $in, ?int $sizeId, bool $halvesAllowed): array
    {
        $byOption = [];
        foreach ($groups as $g) {
            foreach ($g->options as $o) {
                $byOption[$o->id] = [$g, $o];
            }
        }

        $asked = [];
        if (isset($in['modifiers'])) {
            foreach ($in['modifiers'] as $m) {
                $asked[] = [(int) ($m['option_id'] ?? 0), (int) ($m['qty'] ?? 1), (int) ($m['half'] ?? 0)];
            }
        } else {
            foreach ($in['modifier_option_ids'] ?? [] as $id) {
                $asked[] = [(int) $id, 1, 0];
            }
        }

        $blocked = $sizeId
            ? DB::table('option_size_blocks')->where('size_id', $sizeId)->pluck('modifier_option_id')->flip()->all()
            : [];

        $whole = [];   // option id => qty
        $halves = [];  // "option:half" => qty
        foreach ($asked as [$optId, $qty, $half]) {
            if (! isset($byOption[$optId])) {
                throw new ApiException('A selected modifier does not belong to this item.', 'BAD_MODIFIER', 422);
            }
            [$group, $opt] = $byOption[$optId];
            if ($half < 0 || $half > 2) {
                throw new ApiException('Half must be 0 (whole), 1 or 2.', 'BAD_MODIFIER', 422);
            }
            if ($half > 0 && ! $halvesAllowed) {
                throw new ApiException("{$opt->name} can only be put on one half of a build-your-own item.", 'HALVES_NOT_ALLOWED', 422);
            }
            if ($qty < 0 || $qty > $opt->max_qty) {
                throw new ApiException("You can add at most {$opt->max_qty} of {$opt->name}.", 'MODIFIER_QTY_MAX', 422);
            }
            if ($qty > 0 && isset($blocked[$optId])) {
                throw new ApiException("{$opt->name} is not available at this size.", 'BLOCKED_AT_SIZE', 422);
            }
            if ($half > 0) {
                $halves["$optId:$half"] = $qty;
            } else {
                $whole[$optId] = $qty;
            }
        }

        // A default option that is blocked at the chosen size must not stay
        // implicitly included: record it as removed (qty 0 against its default).
        foreach ($blocked as $blockedId => $_) {
            if (isset($byOption[$blockedId]) && ! array_key_exists($blockedId, $whole) && (int) $byOption[$blockedId][1]->default_qty > 0) {
                $whole[$blockedId] = 0;
            }
        }

        $rows = [];
        $perGroup = [];
        foreach ($groups as $g) {
            $n = 0.0;
            foreach ($g->options as $o) {
                $n += $whole[$o->id] ?? (int) $o->default_qty;
                if (array_key_exists($o->id, $whole) && (int) $whole[$o->id] !== (int) $o->default_qty) {
                    $rows[] = ['option' => $o, 'qty' => (int) $whole[$o->id], 'half' => 0, 'default' => (int) $o->default_qty];
                }
                foreach ([1, 2] as $h) {
                    $q = $halves["{$o->id}:$h"] ?? 0;
                    if ($q > 0) {
                        $n += $q * 0.5;
                        $rows[] = ['option' => $o, 'qty' => $q, 'half' => $h, 'default' => 0];
                    }
                }
            }
            $perGroup[$g->id] = $n;
            if ($n + 1e-9 < $g->min_select) {
                throw new ApiException("Choose at least {$g->min_select} for {$g->title}.", 'MODIFIER_MIN', 422);
            }
            if ($g->max_select !== null && $n - 1e-9 > $g->max_select) {
                throw new ApiException("Choose at most {$g->max_select} for {$g->title}.", 'MODIFIER_MAX', 422);
            }
        }

        return $rows;
    }

    /** @param array<int, array{option: ModifierOption, qty: int, half: int, default: int}> $rows */
    public function writeModifiers(OrderItem $line, array $rows): void
    {
        foreach ($rows as $r) {
            OrderItem::create([
                'order_id' => $line->order_id, 'parent_id' => $line->id, 'name' => $r['option']->name,
                'course' => $line->course, 'course_no' => $line->course_no, 'guest_number' => $line->guest_number,
                'qty' => $r['qty'], 'default_qty' => $r['default'], 'half' => $r['half'], 'option_id' => $r['option']->id,
                'unit_price' => $r['option']->price_delta, 'is_modifier' => true, 'status' => OrderItem::NEW,
                'created_by_staff_id' => $line->created_by_staff_id,
            ]);
        }
    }

    /** Current stored modifier rows as request-shaped input (for re-validation after a size or item change). */
    public function currentAsInput(OrderItem $line, Collection $groups): array
    {
        $available = $groups->flatMap(fn ($g) => $g->options->pluck('id'))->flip();

        return ['modifiers' => OrderItem::where('parent_id', $line->id)->where('is_modifier', true)->whereNotNull('option_id')->get()
            ->filter(fn (OrderItem $m) => isset($available[$m->option_id]))
            ->map(fn (OrderItem $m) => ['option_id' => $m->option_id, 'qty' => (int) $m->qty, 'half' => (int) $m->half])
            ->values()->all()];
    }

    public function clearModifiers(OrderItem $line): void
    {
        OrderItem::withTrashed()->where('parent_id', $line->id)->whereNotNull('option_id')->forceDelete();
    }

    public function clearContainers(OrderItem $line): void
    {
        OrderItem::withTrashed()->where('parent_id', $line->id)->whereNotNull('ingredient_id')->forceDelete();
    }

    // ------------------------------------------------------------------ weighed items

    /**
     * Net weight from a scale reading, a barcode label or keyed in by hand.
     *
     * @param  array{gross_kg?:mixed, containers?: array<int, array{ingredient?:mixed, count?:mixed}>, source?:string, scale_status?:string}  $w
     * @return array{net: float, gross: float, source: string, containers: array<int, array{ingredient: Ingredient, count: int}>}
     */
    public function weigh(array $w, Staff $staff, ?\App\Models\Catalog\Item $item = null): array
    {
        $source = $w['source'] ?? 'scale';
        if (! in_array($source, ['scale', 'barcode', 'manual', 'portion'], true)) {
            throw new ApiException('Weight source must be scale, barcode, manual or portion.', 'BAD_WEIGHT', 422);
        }
        if ($source === 'portion') {
            // A fixed portion the menu offers for this item (100 g, 300 g, 500 g...): exact, needs no scale and no key-in right.
            $grams = (int) round(((float) ($w['gross_kg'] ?? 0)) * 1000);
            $offered = array_map('intval', (array) ($item?->weight_portions ?? []));
            if (! $item || ! in_array($grams, $offered, true)) {
                throw new ApiException('That is not one of the portion weights for this item.', 'BAD_PORTION', 422, ['portions_g' => $offered]);
            }

            return ['net' => round($grams / 1000, 3), 'gross' => round($grams / 1000, 3), 'source' => 'portion', 'containers' => []];
        }

        // A scale that cannot give a reading is reported as what it is, never as a zero weight.
        match ($w['scale_status'] ?? 'ok') {
            'hardware_failure' => throw new ApiException('The scale is not working (hardware fault). Use a barcode label or key the weight in, or call a manager.', 'SCALE_HARDWARE_FAILURE', 503),
            'connection_failure' => throw new ApiException('The scale is not connected to this terminal. Check the cable or network, then try again.', 'SCALE_CONNECTION_FAILURE', 503),
            'unstable' => throw new ApiException('The scale reading is still moving. Wait for it to settle and try again.', 'SCALE_UNSTABLE', 422),
            'empty' => throw new ApiException('Nothing is on the scale.', 'SCALE_EMPTY', 422),
            'ok' => null,
            default => throw new ApiException('Unknown scale status.', 'BAD_WEIGHT', 422),
        };

        if ($source === 'manual' && ! $staff->hasPermission('F_EFA')) {
            throw new ApiException("You don't have permission to key in a weight by hand (F_EFA). Use the scale or a barcode label.", 'FORBIDDEN', 403);
        }

        $gross = round((float) ($w['gross_kg'] ?? 0), 3);
        if ($gross <= 0 || $gross > 999.999) {
            throw new ApiException('Enter the weight in kilograms.', 'BAD_WEIGHT', 422);
        }

        $tare = 0.0;
        $containers = [];
        foreach ($w['containers'] ?? [] as $c) {
            $ref = $c['ingredient'] ?? null;
            $ing = Ingredient::where('is_container', true)->where(fn ($q) => $q->where('code', $ref)->orWhere('id', is_numeric($ref) ? (int) $ref : 0))->first();
            $count = (int) ($c['count'] ?? 1);
            if (! $ing || $count < 1 || $count > 20) {
                throw new ApiException('Unknown container.', 'BAD_CONTAINER', 422);
            }
            $tare += (float) $ing->tare_kg * $count;
            $containers[] = ['ingredient' => $ing, 'count' => $count];
        }

        $net = round($gross - $tare, 3);
        if ($net < 0.001) {
            throw new ApiException('The weight is no more than the containers weigh.', 'WEIGHT_TOO_LOW', 422);
        }

        return ['net' => $net, 'gross' => $gross, 'source' => $source, 'containers' => $containers];
    }

    /** @param array<int, array{ingredient: Ingredient, count: int}> $containers */
    public function writeContainers(OrderItem $line, array $containers): void
    {
        foreach ($containers as $c) {
            OrderItem::create([
                'order_id' => $line->order_id, 'parent_id' => $line->id, 'name' => $c['ingredient']->name,
                'course' => $line->course, 'course_no' => $line->course_no, 'guest_number' => $line->guest_number,
                'qty' => $c['count'], 'unit_price' => 0, 'is_modifier' => true, 'ingredient_id' => $c['ingredient']->id,
                'entry_source' => 'container', 'status' => OrderItem::NEW, 'created_by_staff_id' => $line->created_by_staff_id,
            ]);
        }
    }

    // ------------------------------------------------------------------ courses

    public static function coursesEnabled(Order $order): bool
    {
        return ServiceRules::coursesOn() && in_array($order->order_type, (array) config('pos.courses.order_types', []), true);
    }

    public static function courseName(int $n): string
    {
        return (string) (config('pos.courses.names')[$n] ?? ($n === 0 ? 'VIP' : "Course $n"));
    }

    /**
     * @return array{0: int, 1: bool} course number and whether it was folded into the first course
     */
    public function course(Order $order, ?Item $item, ?int $requested): array
    {
        if (! self::coursesEnabled($order)) {
            if ($requested !== null && $requested !== 1) {
                throw new ApiException('Courses are not used on this kind of order.', 'COURSES_NOT_AVAILABLE', 422);
            }

            return [1, false];
        }

        $n = $requested ?? ($item?->default_course_no ?? 1);
        if ($n < 0) {
            throw new ApiException('Course must be 0 (VIP) or higher.', 'BAD_COURSE', 422);
        }
        $max = (int) config('pos.courses.max', 4);
        if ($n > $max) {
            return [1, true];   // beyond the configured maximum folds into the first course
        }

        return [$n, false];
    }

    // ------------------------------------------------------------------ labels

    /** Text for a modifier row on screen and on the ticket. */
    public static function label(OrderItem $m, ?bool $relative = null): string
    {
        $relative ??= (bool) config('pos.show_relative_modifier_qty', true);
        $q = (float) $m->qty;
        $d = (float) $m->default_qty;
        $count = $q > 1 ? (int) $q.'× ' : '';

        if ($m->half) {
            return $count.$m->name.($m->half === 1 ? ' (left half)' : ' (right half)');
        }
        if ($q <= 0) {
            return 'No '.$m->name;
        }
        if ($relative && $d > 0 && $q > $d) {
            return ($q - $d > 1 ? '+'.(int) ($q - $d).' ' : 'Extra ').$m->name;
        }
        if ($relative && $d > 0 && $q < $d) {
            return 'Less '.$m->name;
        }

        return $count.$m->name;
    }
}

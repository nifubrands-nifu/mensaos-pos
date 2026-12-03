<?php

namespace App\Services\Catalog;

use App\Models\Catalog\Item;
use App\Models\Catalog\ItemPrice;
use App\Models\Catalog\PriceList;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Effective-price resolver. For a given moment the winning list is the
 * highest-priority scheduled list that is active right now AND prices the
 * item (and size); otherwise the default list. The result names the list so
 * an order line can snapshot it (Phase 4) and later price changes never
 * rewrite history.
 */
class PriceResolver
{
    /** @var Collection<int, PriceList>|null */
    private ?Collection $cachedLists = null;

    /** @var array<int, array<string, ItemPrice>> */
    private array $cachedPrices = [];

    /** @return Collection<int, PriceList> lists to try, best first, default list last */
    public function candidateLists(?CarbonInterface $at = null): Collection
    {
        $at ??= now();
        $this->cachedLists ??= PriceList::where('is_active', true)->get();

        // A list the back office gave an effective window is judged now, so a scheduled change starts and ends on time even offline.
        $live = fn (PriceList $l) => (! $l->effective_from || $l->effective_from->lte($at)) && (! $l->effective_to || $l->effective_to->gt($at));
        $scheduled = $this->cachedLists
            ->filter($live)
            ->reject(fn (PriceList $l) => $l->is_default)
            ->filter(fn (PriceList $l) => self::isScheduledAt($l, $at))
            ->sortByDesc('priority');

        return $scheduled->concat($this->cachedLists->filter($live)->where('is_default', true))->values();
    }

    /**
     * @return array{price: string, price_list_id: int, price_list: string}|null
     */
    public function resolve(Item $item, ?int $sizeId = null, ?CarbonInterface $at = null): ?array
    {
        $rows = $this->pricesFor($item);

        foreach ($this->candidateLists($at) as $list) {
            $row = $rows[$list->id.':'.($sizeId ?? 0)] ?? null;
            if ($row) {
                return [
                    'price' => number_format((float) $row->price, 2, '.', ''),
                    'price_list_id' => $list->id,
                    'price_list' => $list->code,
                ];
            }
        }

        return null;
    }

    /**
     * The price on one named list (a price category's list, or one forced off schedule), or null when that list
     * does not price the item at this size.
     *
     * @return array{price: string, price_list_id: int, price_list: string}|null
     */
    public function resolveOnList(Item $item, ?int $sizeId, int $listId): ?array
    {
        $row = $this->pricesFor($item)[$listId.':'.($sizeId ?? 0)] ?? null;
        $list = $row ? PriceList::find($listId) : null;

        return $row && $list ? [
            'price' => number_format((float) $row->price, 2, '.', ''),
            'price_list_id' => $list->id,
            'price_list' => $list->code,
        ] : null;
    }

    /** True when the list's day and time window covers $at (overnight windows belong to the day they start). */
    public static function isScheduledAt(PriceList $list, CarbonInterface $at): bool
    {
        $days = $list->days;
        $from = $list->starts_at ? substr($list->starts_at, 0, 8) : null;
        $to = $list->ends_at ? substr($list->ends_at, 0, 8) : null;
        $time = $at->format('H:i:s');
        $today = $at->dayOfWeekIso;
        $dayOk = fn (int $d) => empty($days) || in_array($d, $days, true);

        if ($from === null || $to === null || $from === $to) {
            return $dayOk($today);
        }
        if ($from < $to) {
            return $dayOk($today) && $time >= $from && $time < $to;
        }
        // Overnight, e.g. 22:00 to 02:00.
        if ($time >= $from) {
            return $dayOk($today);
        }

        return $time < $to && $dayOk($today === 1 ? 7 : $today - 1);
    }

    /** @return array<string, ItemPrice> keyed "listId:sizeId" (sizeId 0 = no size) */
    private function pricesFor(Item $item): array
    {
        return $this->cachedPrices[$item->id] ??= $item->prices
            ->mapWithKeys(fn (ItemPrice $p) => [$p->price_list_id.':'.($p->size_id ?? 0) => $p])
            ->all();
    }
}

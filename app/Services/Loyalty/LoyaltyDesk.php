<?php

namespace App\Services\Loyalty;

use App\Exceptions\ApiException;
use App\Models\Discount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderLoyalty;
use App\Models\Plugin;
use App\Models\Staff;
use App\Plugins\PluginManager;
use App\Services\Orders\AdjustmentService;
use App\Services\Orders\TotalsService;
use Illuminate\Support\Facades\DB;

/** The till's side of loyalty: identify the guest, ask for a quote, put the discount on the order. Never decides a reward itself. */
class LoyaltyDesk
{
    public function __construct(private readonly PluginManager $plugins, private readonly AdjustmentService $adjust, private readonly TotalsService $totals) {}

    public static function plugin(): ?Plugin
    {
        return Plugin::where('type', 'loyalty')->where('enabled', true)->orderBy('id')->first();
    }

    private function provider(): \App\Plugins\Contracts\LoyaltyProvider
    {
        $row = self::plugin() ?? throw new ApiException('Loyalty is not switched on for this till.', 'LOYALTY_OFF', 409);

        return $this->plugins->instance($row);
    }

    /** Runs a provider call so a broken plugin becomes a readable message, not an error page. */
    private function run(\Closure $fn): mixed
    {
        $row = self::plugin() ?? throw new ApiException('Loyalty is not switched on for this till.', 'LOYALTY_OFF', 409);

        try {
            return $fn($this->plugins->instance($row));
        } catch (ApiException $e) {
            throw $e;   // already readable, with its own status
        } catch (\Throwable $e) {
            report($e);
            throw new ApiException('Loyalty is not responding. Carry on without it, or try again.', 'LOYALTY_UNAVAILABLE', 503);
        }
    }

    /** @return array<string, mixed> the guest card and, if auto-apply is on, what applied */
    public function identify(Order $order, Staff $staff, string $token): array
    {
        $this->adjust->assertOpen($order);
        $card = $this->run(fn ($p) => $p->identify($token, 'POS-'.$order->id));
        $card['status'] === 'active' || throw new ApiException('This guest\'s loyalty membership is not active.', 'LOYALTY_INACTIVE', 422);
        OrderLoyalty::updateOrCreate(['order_id' => $order->id], ['guest_ref' => (string) $card['ref'], 'guest_name' => (string) $card['name'], 'points' => (int) $card['points'], 'tier' => $card['tier'] ?? null, 'applied' => null, 'combos' => null, 'notes' => null]);
        Discount::where('order_id', $order->id)->whereIn('kind', ['loyalty', 'custom'])->delete();
        WalletDesk::remember((string) $card['ref'], (array) ($card['wallets'] ?? []));

        return self::safeCard($card);
    }

    /** The card as the screen may see it: balances yes, the offline secret never. @param array<string, mixed> $card @return array<string, mixed> */
    public static function safeCard(array $card): array
    {
        $card['wallets'] = array_map(function ($w) {
            unset($w['offline']['secret']);

            return $w;
        }, (array) ($card['wallets'] ?? []));

        return $card;
    }

    /** Asks the Back Office what the guest earns on the order as it stands and puts the discount on it. Safe to repeat: it replaces what it put before. */
    public function apply(Order $order, Staff $staff, ?string $giftCardSeries = null): void
    {
        $this->adjust->assertOpen($order);
        $ol = OrderLoyalty::firstOrCreate(['order_id' => $order->id]);   // no guest yet: only combos, which need no guest, can apply
        Discount::where('order_id', $order->id)->where('kind', 'loyalty')->delete();
        $order->unsetRelation('discounts')->unsetRelation('items');
        $t = $this->totals->forOrder($order->load(['items', 'discounts']));
        $net = max(0, TotalsService::cents($t['subtotal']) - TotalsService::cents($t['discount']));
        $lines = $this->lines($order);
        $giftCardSeries = $giftCardSeries ?: ($ol->notes['gift_card_series'] ?? null);
        $q = $this->run(fn ($p) => $p->quote($ol->guest_ref ?: null, ['order_type' => $order->order_type_code ?: $order->order_type, 'total_cents' => $net, 'lines' => $lines] + ($giftCardSeries ? ['gift_card_series' => $giftCardSeries] : [])));
        $combos = array_map(fn ($c) => (array) $c, $q['combos'] ?? []);
        $applied = array_map(fn ($o) => ['campaign_id' => (int) $o['campaign_id'], 'version' => (int) $o['version'], 'name' => (string) $o['name'], 'discount_cents' => (int) $o['discount_cents'], 'bonus_points' => (int) $o['bonus_points'], 'surcharge_cents' => (int) ($o['surcharge_cents'] ?? 0)], $q['offers']);
        if ($q['discount_cents'] > 0) {
            Discount::create(['order_id' => $order->id, 'type' => 'fixed_amount', 'source' => 'manual', 'value' => $q['discount_cents'] / 100, 'stackable' => true, 'sign' => -1,
                'label' => mb_substr('Loyalty: '.implode(', ', array_merge(array_map(fn ($c) => (string) ($c['name'] ?? 'Combo'), $combos), array_map(fn ($a) => $a['name'], array_filter($applied, fn ($a) => $a['discount_cents'] > 0)))), 0, 120), 'kind' => 'loyalty', 'detail' => ['mode' => 'fixed_amount', 'guest' => $ol->guest_ref],
                'applied_by_staff_id' => $staff->id]);
        }
        if (($q['surcharge_cents'] ?? 0) > 0) {   // a campaign's surcharge: the same row as a discount with sign +1, so totals, receipt and tax follow the normal path
            Discount::create(['order_id' => $order->id, 'type' => 'fixed_amount', 'source' => 'manual', 'value' => $q['surcharge_cents'] / 100, 'stackable' => true, 'sign' => 1,
                'label' => mb_substr('Surcharge: '.implode(', ', array_map(fn ($a) => $a['name'], array_filter($applied, fn ($a) => ($a['surcharge_cents'] ?? 0) > 0))), 0, 120), 'kind' => 'loyalty', 'detail' => ['mode' => 'fixed_amount', 'guest' => $ol->guest_ref, 'surcharge' => true],
                'applied_by_staff_id' => $staff->id]);
        }
        $allow = (float) ($q['custom_discount_percent'] ?? 0);
        $mine = Discount::where('order_id', $order->id)->where('kind', 'custom')->first();
        if ($mine && (float) $mine->value > $allow) {   // the campaign no longer allows what was typed
            $mine->delete();
        }
        $ol->update(['applied' => $applied, 'combos' => $combos, 'notes' => ['gift_card_series' => $giftCardSeries, 'gift_card_last4' => $ol->notes['gift_card_last4'] ?? null, 'gifts' => $q['gifts'], 'messages' => $q['messages'], 'bonus_points' => $q['bonus_points'], 'surcharge_cents' => (int) ($q['surcharge_cents'] ?? 0), 'custom_discount_percent' => (float) ($q['custom_discount_percent'] ?? 0)]]);
    }

    public function remove(Order $order): void
    {
        $this->adjust->assertOpen($order);
        Discount::where('order_id', $order->id)->whereIn('kind', ['loyalty', 'custom'])->delete();
        OrderLoyalty::where('order_id', $order->id)->delete();
    }

    /** The guest pays with a gift card: its series is sent with the quote so a campaign for that series can apply. Needs an identified guest. */
    public function giftCard(Order $order, Staff $staff, string $number, ?string $pin): void
    {
        $this->adjust->assertOpen($order);
        $ol = OrderLoyalty::where('order_id', $order->id)->first() ?? throw new ApiException('Identify the guest first.', 'GUEST_REQUIRED', 422);
        $ol->guest_ref ?: throw new ApiException('Identify the guest first.', 'GUEST_REQUIRED', 422);
        $card = $this->run(fn ($p) => $p->giftCard($number, $pin));
        $card['status'] === 'active' || throw new ApiException('That gift card is '.($card['status'] ?: 'not active').'.', 'GIFTCARD_INACTIVE', 422);
        $card['series'] ?: throw new ApiException('That gift card belongs to no series, so no campaign can apply.', 'GIFTCARD_NO_SERIES', 422);
        $digits = preg_replace('/\D/', '', $number) ?? '';
        $ol->update(['notes' => array_merge((array) $ol->notes, ['gift_card_series' => $card['series'], 'gift_card_last4' => substr($digits, -4)])]);
        $this->apply($order, $staff, $card['series']);
    }

    /** The cashier takes off a custom percentage within what the campaign allows. */
    public function customDiscount(Order $order, Staff $staff, float $percent, string $reason): void
    {
        $ol = OrderLoyalty::where('order_id', $order->id)->first();
        $this->adjust->applyCustom($order, $staff, $percent, $reason, (float) ($ol?->notes['custom_discount_percent'] ?? 0));
    }

    /** @return list<array{id: int, unit_price_cents: int, sku: ?string, category: ?string, qty: float}> */
    public function lines(Order $order): array
    {
        $rows = OrderItem::where('order_id', $order->id)->where('is_modifier', false)->where('is_comment', false)->whereNull('delete_reason_code')->get();
        $ids = $rows->pluck('item_id')->filter()->unique()->values();
        $skus = $ids->isEmpty() ? collect() : DB::table('items')->whereIn('id', $ids)->pluck('sku', 'id');
        $cats = $ids->isEmpty() ? collect() : DB::table('category_items')->join('categories', 'categories.id', '=', 'category_items.category_id')->whereIn('category_items.item_id', $ids)->orderBy('category_items.id')->get(['category_items.item_id', 'categories.name'])->unique('item_id')->pluck('name', 'item_id');

        $mods = OrderItem::where('order_id', $order->id)->where('is_modifier', true)->whereNull('delete_reason_code')->get()->groupBy('parent_id');
        $modCents = fn ($i) => (int) $mods->get($i->id, collect())->sum(fn ($m) => (int) round(TotalsService::cents($m->unit_price) * max(0, (float) $m->qty - (float) $m->default_qty) * ($m->half ? 0.5 : 1)));

        return $rows->map(fn ($i) => ['id' => $i->id, 'mod_cents' => $modCents($i), 'unit_price_cents' => TotalsService::cents($i->unit_price), 'sku' => $i->item_id ? ($skus[$i->item_id] ?? null) : null, 'category' => $i->item_id ? ($cats[$i->item_id] ?? null) : null, 'qty' => (float) $i->qty])->all();
    }

    /** What the closed order tells the Back Office: the guest, the exact offers (a discount the cashier removed counts as zero) and the combos. @return array<string, mixed>|null */
    public static function forJournal(Order $o): ?array
    {
        $ol = OrderLoyalty::where('order_id', $o->id)->first();
        if (! $ol || (! $ol->applied && ! $ol->combos && ! $ol->guest_ref)) {
            return null;
        }
        $has = Discount::where('order_id', $o->id)->where('kind', 'loyalty')->exists();

        return ['ref' => $ol->guest_ref, 'applied' => array_map(fn ($a) => ['campaign_id' => $a['campaign_id'], 'version' => $a['version'], 'discount_cents' => $has ? $a['discount_cents'] : 0], $ol->applied ?? []),
            'combos' => $has ? array_values($ol->combos ?? []) : []];
    }

    /** The phone a receipt should go to, typed by the cashier with the guest's agreement. @return array{phone: string, channel: string}|null */
    public static function receiptFor(Order $o): ?array
    {
        $ol = OrderLoyalty::where('order_id', $o->id)->first();

        return $ol && $ol->receipt_phone ? ['phone' => $ol->receipt_phone, 'channel' => $ol->receipt_channel ?: 'whatsapp'] : null;
    }

    public function receipt(Order $order, string $phone, string $channel): void
    {
        $this->adjust->assertOpen($order);
        $digits = preg_replace('/[^\d+]/', '', $phone) ?? '';
        strlen(ltrim($digits, '+')) >= 9 && strlen(ltrim($digits, '+')) <= 15 || throw new ApiException('That phone number does not look right.', 'RECEIPT_PHONE', 422);
        in_array($channel, ['whatsapp', 'sms'], true) || throw new ApiException('Choose WhatsApp or SMS.', 'RECEIPT_CHANNEL', 422);
        OrderLoyalty::updateOrCreate(['order_id' => $order->id], ['receipt_phone' => $digits, 'receipt_channel' => $channel]);
    }

    /** The guest pays money in at the till (by whatever tender the cashier took it with) and the Back Office credits the wallet. @return array<string, mixed> */
    public function topUp(Order $order, string $program, int $cents, string $key): array
    {
        $ol = OrderLoyalty::where('order_id', $order->id)->first();
        ($ol && $ol->guest_ref) || throw new ApiException('Identify the guest first.', 'LOYALTY_NO_GUEST', 409);
        $cents > 0 || throw new ApiException('Enter an amount.', 'TOPUP_AMOUNT', 422);

        return $this->run(fn ($p) => $p->topUp((string) $ol->guest_ref, $program, $cents, $key));
    }
}

<?php

namespace App\Services\Sync;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * The published Back Office configuration as the POS uses it. It is read from the last verified package, and the effective-date
 * windows are evaluated NOW, so a price-style change scheduled for 18:00 takes effect at 18:00 even if the POS is offline.
 * Anything the POS cannot apply says so in warnings rather than silently doing something else.
 *
 * Applied to the running config at boot:
 *   currency (the active base)      -> pos.currency, pos.currency_symbol
 *   tax (active, effective)         -> pos.taxes (each tax or levy, worked out per line), pos.tax_rate (sum of rates), pos.tax_inclusive
 *   service_fee (percent)           -> pos.discounts.service_charge (enabled, rates, order types)
 * Applied when the package arrives (ConfigApplier): void reasons, house accounts, price lists and their prices.
 * Used on demand: payment types (which tenders are offered), cash movement types (what a deposit or withdrawal is for), order types; the rest is stored for later phases.
 */
final class SyncConfig
{
    private static ?array $package = null;

    private static bool $loaded = false;

    public static function forget(): void
    {
        self::$package = null;
        self::$loaded = false;
    }

    public static function package(): ?array
    {
        if (! self::$loaded) {
            try {
                self::$package = SyncState::get('package');
            } catch (Throwable) {
                self::$package = null;   // table not there yet (before migrating), or no database: run on local config
            }
            self::$loaded = true;
        }

        return self::$package;
    }

    public static function version(): ?int
    {
        return self::package()['version'] ?? null;
    }

    /** Rows of one entity that are switched on and inside their effective window right now. @return list<array<string, mixed>> */
    public static function active(string $entity, ?Carbon $now = null): array
    {
        $now ??= now();

        return array_values(array_filter(self::package()['entities'][$entity] ?? [], function ($r) use ($now) {
            if (! ($r['is_active'] ?? false)) {
                return false;
            }
            if (! empty($r['effective_from']) && Carbon::parse($r['effective_from'])->gt($now)) {
                return false;
            }

            return empty($r['effective_to']) || Carbon::parse($r['effective_to'])->gt($now);
        }));
    }

    /** The login-screen logo the back office sent (a small png/jpeg/webp data URI), or null. */
    public static function logo(): ?string
    {
        foreach (self::active('branding') as $r) {
            $img = $r['data']['image'] ?? null;
            if (($r['code'] ?? '') === 'POS_LOGIN' && is_string($img) && preg_match('#^data:image/(png|jpeg|webp);base64,[A-Za-z0-9+/=]+$#', $img) && strlen($img) <= 300000) {
                return $img;
            }
        }

        return null;
    }

    /** The picture for the sign-in screen's left panel, as the back office processed it (jpeg/webp up to a few MB), or null. @return array{mime: string, bytes: string, sha1: string}|null */
    public static function loginImage(): ?array
    {
        foreach (self::active('branding') as $r) {
            $img = $r['data']['image'] ?? null;
            if (($r['code'] ?? '') === 'POS_LOGIN_IMAGE' && is_string($img) && strlen($img) <= 16000000 && preg_match('#^data:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/=]+)$#', $img, $m)) {
                $bytes = base64_decode($m[2], true);

                return $bytes === false ? null : ['mime' => $m[1], 'bytes' => $bytes, 'sha1' => sha1($bytes)];
            }
        }

        return null;
    }

    /** True when the back office has defined payment types and this POS plugin is not one of the active ones. */
    public static function blocksPlugin(string $pluginId): bool
    {
        if (! self::package() || empty(self::package()['entities']['payment_type'] ?? [])) {
            return false;   // nothing defined centrally: every installed plugin stays available
        }
        foreach (self::active('payment_type') as $t) {
            if (($t['data']['plugin_id'] ?? null) === $pluginId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Back-office payment types that need no POS plugin (blank or 'manual' plugin id): the cashier records the money taken another way.
     *
     * @return list<array{code: string, name: string, family: string, requires_reference: bool}>
     */
    public static function manualTenders(): array
    {
        $out = [];
        foreach (self::active('payment_type') as $t) {
            $pid = trim((string) ($t['data']['plugin_id'] ?? ''));
            if ($pid !== '' && $pid !== 'manual') {
                continue;
            }
            $out[] = [
                'code' => (string) ($t['code'] ?? ''),
                'name' => (string) ($t['name'] ?? $t['code'] ?? 'Payment'),
                'family' => (string) ($t['data']['family'] ?? 'other') ?: 'other',
                'requires_reference' => (bool) ($t['data']['requires_reference'] ?? false),
                'redeem' => in_array(($t['data']['redeem'] ?? ''), ['voucher', 'coupon', 'points'], true) ? $t['data']['redeem'] : null,
            ];
        }

        return array_values(array_filter($out, fn ($m) => $m['code'] !== ''));
    }

    /**
     * Cash movement types the back office defines (opening float, paid out, cash drop, petty cash…), active and in their window now.
     *
     * @return list<array{code: string, name: string, direction: string, requires_reason: bool, requires_approval: bool, requires_reference: bool}>
     */
    public static function movementTypes(): array
    {
        $out = [];
        foreach (self::active('movement_type') as $t) {
            $d = $t['data'] ?? [];
            if (! in_array($d['direction'] ?? '', ['in', 'out'], true) || ($t['code'] ?? '') === '') {
                continue;
            }
            $out[] = ['code' => (string) $t['code'], 'name' => (string) ($t['name'] ?? $t['code']), 'direction' => $d['direction'], 'requires_reason' => (bool) ($d['requires_reason'] ?? false),
                'requires_approval' => (bool) ($d['requires_approval'] ?? false), 'requires_reference' => (bool) ($d['requires_reference'] ?? false)];
        }

        return $out;
    }

    /** The POS order type a back office order type stands on (take-out and delivery both run as POS take-out orders). */
    public static function posType(string $boType): string
    {
        return match ($boType) {
            'takeout', 'delivery' => 'take_out',
            default => $boType,
        };
    }

    /**
     * The back office order type a new order of this POS type starts as. When several share a POS type the first by code wins, except that
     * a delivery order prefers a "delivery" one and anything else avoids it.
     *
     * @return array{code: string, name: string, price_category: ?string, service_fee: bool, requires_customer: bool, requires_table: bool}|null
     */
    public static function orderTypeFor(string $posType, ?string $channel = null): ?array
    {
        $fit = array_values(array_filter(self::active('order_type'), fn ($t) => self::posType((string) ($t['data']['pos_type'] ?? '')) === $posType));
        if (! $fit) {
            return null;
        }
        $delivery = fn ($t) => ($t['data']['pos_type'] ?? '') === 'delivery';
        $pick = collect($fit)->first(fn ($t) => $channel === 'delivery' ? $delivery($t) : ! $delivery($t)) ?? $fit[0];

        return self::shapeOrderType($pick);
    }

    /** @return array{code: string, name: string, price_category: ?string, service_fee: bool, requires_customer: bool, requires_table: bool}|null */
    public static function orderTypeByCode(?string $code): ?array
    {
        if (! $code) {
            return null;
        }
        $t = collect(self::active('order_type'))->first(fn ($t) => ($t['code'] ?? null) === $code);

        return $t ? self::shapeOrderType($t) : null;
    }

    private static function shapeOrderType(array $t): array
    {
        $d = $t['data'] ?? [];

        return ['code' => (string) $t['code'], 'name' => (string) ($t['name'] ?? $t['code']), 'price_category' => ! empty($d['price_category']) ? (string) $d['price_category'] : null,
            'service_fee' => (bool) ($d['service_fee'] ?? false), 'requires_customer' => (bool) ($d['requires_customer'] ?? false), 'requires_table' => (bool) ($d['requires_table'] ?? false)];
    }

    /**
     * The back office price category (its code) an order of this POS type starts with, if the order type names one.
     */
    public static function categoryForOrderType(string $posType): ?string
    {
        return self::orderTypeFor($posType)['price_category'] ?? null;
    }

    /** Whether a service charge may go on this order: always, unless the back office order type it started as has the service fee switched off. */
    public static function serviceAllowedFor(\App\Models\Order $order): bool
    {
        $t = self::orderTypeByCode($order->order_type_code) ?? self::orderTypeFor((string) $order->order_type, $order->fulfilment === 'delivery' ? 'delivery' : null);

        return $t ? $t['service_fee'] : true;
    }

    /** Pushes the package into the running config. Safe to call on every request; does nothing without a package. */
    public static function applyToRuntime(): void
    {
        if (! self::package()) {
            return;
        }
        if ($base = collect(self::active('currency'))->first(fn ($c) => $c['data']['is_base'] ?? false)) {
            config(['pos.currency' => $base['code'], 'pos.currency_symbol' => $base['data']['symbol'] ?? $base['code']]);
        }
        if ($taxes = self::active('tax')) {
            $list = collect($taxes)->sortBy(fn ($t) => mb_strtolower((string) $t['code']))->map(fn ($t) => [
                'code' => (string) $t['code'], 'name' => (string) ($t['name'] ?? $t['code']), 'rate' => (float) ($t['data']['rate'] ?? 0), 'inclusive' => (bool) ($t['data']['inclusive'] ?? true),
                'kind' => ($t['data']['kind'] ?? 'tax') === 'levy' ? 'levy' : 'tax', 'compound' => (bool) ($t['data']['compound'] ?? false),
            ])->filter(fn ($t) => $t['rate'] > 0)->values()->all();
            // pos.taxes is what the till works out line by line; pos.tax_rate stays as the plain sum for anything that only needs one figure
            config(['pos.taxes' => $list, 'pos.tax_rate' => (float) array_sum(array_column($list, 'rate')), 'pos.tax_inclusive' => (bool) ($taxes[0]['data']['inclusive'] ?? true)]);
        } elseif (! empty(self::package()['entities']['tax'] ?? [])) {
            config(['pos.taxes' => [], 'pos.tax_rate' => 0.0]);   // taxes are defined centrally and none is in force now
        }
        $fee = collect(self::active('service_fee'))->first(fn ($f) => ($f['data']['mode'] ?? '') === 'percent');
        if ($fee) {
            $alts = array_values(array_filter(array_map('trim', explode(',', (string) ($fee['data']['alternates'] ?? ''))), 'is_numeric'));
            config(['pos.discounts.service_charge' => [
                'enabled' => true, 'rates' => array_map('floatval', array_merge([$fee['data']['value']], $alts)),
                'order_types' => array_values(array_unique(array_map(fn ($t) => self::posType($t), array_filter(array_map('trim', explode(',', (string) ($fee['data']['order_types'] ?? ''))))))),
            ]]);
        } elseif (! empty(self::package()['entities']['service_fee'] ?? [])) {
            config(['pos.discounts.service_charge.enabled' => false]);
        }
    }
}

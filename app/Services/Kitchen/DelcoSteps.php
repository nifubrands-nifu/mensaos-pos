<?php

namespace App\Services\Kitchen;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Services\AuditLogger;
use App\Services\Sync\SyncConfig;
use App\Support\AuditEvents;
use Illuminate\Support\Carbon;

/**
 * The steps a collection, delivery or quick service order shows on the customer display, set in the Back Office (`display_step`), e.g.
 * Received -> Preparing -> Packaging -> Ready. Each step has a trigger:
 *
 *   received   the order has been sent to the kitchen          preparing  a chef has started on any line
 *   ready      every line is ready (or already served)         manual     staff confirm it on the dispatch screen (packaging, out for delivery…)
 *
 * Steps are strictly in order: an order is on the last step whose own condition and every earlier one are met, so "Ready" never
 * shows while "Packaging" (a manual step before it) is still waiting. When every line is served the order is finished; it leaves the
 * display after `display_hold_seconds`. Without Back Office steps the display uses Received, Preparing, Ready.
 */
final class DelcoSteps
{
    public const TRIGGERS = ['received', 'preparing', 'ready', 'manual'];

    private const DEFAULT = [['code' => 'received', 'name' => 'Received', 'trigger' => 'received', 'applies_to' => 'both'], ['code' => 'preparing', 'name' => 'Preparing', 'trigger' => 'preparing', 'applies_to' => 'both'],
        ['code' => 'ready', 'name' => 'Ready', 'trigger' => 'ready', 'applies_to' => 'both']];

    public static function kind(Order $o): ?string
    {
        if ($o->fulfilment === 'delivery') {
            return 'delivery';
        }

        if ($o->order_type === 'quick_service') {
            return 'quick';
        }

        return $o->order_type === 'take_out' ? 'collection' : null;
    }

    /** @return list<array{code: string, name: string, trigger: string, applies_to: string}> the steps for collection or delivery, in order */
    public static function steps(string $kind): array
    {
        $rows = [];
        foreach (SyncConfig::active('display_step') as $r) {
            $d = $r['data'] ?? [];
            if (! in_array($d['trigger'] ?? '', self::TRIGGERS, true) || ($r['code'] ?? '') === '') {
                continue;
            }
            $applies = in_array($d['applies_to'] ?? '', ['collection', 'delivery', 'quick', 'all'], true) ? $d['applies_to'] : 'both';
            // 'both' = collection and delivery (as before), 'all' = every kind, 'quick' = quick service only
            if ($applies !== 'all' && ! ($applies === 'both' && $kind !== 'quick') && $applies !== $kind) {
                continue;
            }
            $rows[] = ['code' => mb_substr((string) $r['code'], 0, 40), 'name' => mb_substr((string) ($r['name'] ?? $r['code']), 0, 40), 'trigger' => $d['trigger'], 'applies_to' => $applies, 'position' => (int) ($d['position'] ?? 0)];
        }
        if (! $rows) {
            return self::DEFAULT;
        }
        usort($rows, fn ($a, $b) => [$a['position'], $a['code']] <=> [$b['position'], $b['code']]);

        return array_map(fn ($r) => array_diff_key($r, ['position' => 1]), $rows);
    }

    /** @return list<OrderItem> */
    private function lines(Order $o): array
    {
        return OrderItem::where('order_id', $o->id)->where('is_modifier', false)->where('is_comment', false)->where('status', '!=', OrderItem::NEW)->get()->all();
    }

    private function done(Order $o): array
    {
        return (array) (json_decode((string) $o->delco_steps_done, true) ?: []);
    }

    private function met(array $step, array $lines, array $manual): bool
    {
        if (! $lines) {
            return false;
        }
        $status = array_map(fn ($l) => $l->status, $lines);

        return match ($step['trigger']) {
            'received' => true,
            'preparing' => (bool) array_intersect($status, ['cooking', 'ready', 'served']),
            'ready' => ! array_diff($status, ['ready', 'served']),
            'manual' => isset($manual[$step['code']]),
        };
    }

    /**
     * Where an order stands.
     *
     * @return array{kind: ?string, steps: list<array{code: string, name: string, state: string}>, current: ?string, current_name: ?string, current_index: int, next_manual: ?array{code: string, name: string}, finished: bool}
     */
    public function state(Order $o): array
    {
        $kind = self::kind($o);
        if (! $kind) {
            return ['kind' => null, 'steps' => [], 'current' => null, 'current_name' => null, 'current_index' => -1, 'next_manual' => null, 'finished' => false];
        }
        $steps = self::steps($kind);
        $lines = $this->lines($o);
        $manual = $this->done($o);
        $idx = -1;
        foreach ($steps as $i => $s) {
            if (! $this->met($s, $lines, $manual)) {
                break;
            }
            $idx = $i;
        }
        $finished = $lines && ! array_filter($lines, fn ($l) => $l->status !== 'served');
        if ($finished) {
            $idx = count($steps) - 1;                                       // served: nothing is left to wait for
        }
        $next = $steps[$idx + 1] ?? null;

        return ['kind' => $kind, 'steps' => array_map(fn ($s, $i) => ['code' => $s['code'], 'name' => $s['name'], 'state' => $i < $idx ? 'done' : ($i === $idx ? 'current' : 'todo')], $steps, array_keys($steps)),
            'current' => $steps[$idx]['code'] ?? null, 'current_name' => $steps[$idx]['name'] ?? null, 'current_index' => $idx,
            'next_manual' => $next && $next['trigger'] === 'manual' ? ['code' => $next['code'], 'name' => $next['name']] : null, 'finished' => $finished];
    }

    /** The manual step staff may confirm right now, for the dispatch screen. @return array{code: string, name: string}|null */
    public function next(Order $o): ?array
    {
        return $this->state($o)['next_manual'];
    }

    /** Staff confirm a manual step (packaging done, out for delivery). Only the next step in order, and only when it is manual. */
    public function advance(Staff $staff, Order $o, string $code): array
    {
        $st = $this->state($o);
        if (! $st['kind']) {
            throw new ApiException('Steps are for collection, delivery and quick service orders.', 'NOT_DELCO', 422);
        }
        if (! $st['next_manual'] || $st['next_manual']['code'] !== $code) {
            throw new ApiException($st['next_manual'] ? 'The next step is "'.$st['next_manual']['name'].'".' : 'There is no step for staff to confirm yet.', 'BAD_STATE', 409);
        }
        $done = $this->done($o) + [$code => Carbon::now()->toIso8601String()];
        $o->forceFill(['delco_steps_done' => json_encode($done)])->saveQuietly();
        AuditLogger::log(AuditEvents::DELIVERY_STATUS, $o->id, ['step' => $code], null, $staff->id);

        return $this->state($o->refresh());
    }

    /**
     * Collection and delivery orders on the customer display: the ones with sent lines that are not all served, plus finished ones for the hold time.
     *
     * @return array{steps: array<string, list<array{code: string, name: string}>>, orders: list<array<string, mixed>>}
     */
    public function board(): array
    {
        $hold = KitchenSettings::get()['display_hold_seconds'];
        $orders = Order::where(fn ($q) => $q->whereIn('order_type', ['take_out', 'quick_service'])->orWhere('fulfilment', 'delivery'))->whereIn('status', [...Order::LIVE, 'closed'])
            ->where('opened_at', '>=', now()->subDay())->whereIn('id', OrderItem::where('status', '!=', OrderItem::NEW)->where('is_modifier', false)->select('order_id'))->orderBy('id')->get();
        $out = [];
        foreach ($orders as $o) {
            $st = $this->state($o);
            if ($st['finished']) {
                $last = OrderItem::where('order_id', $o->id)->max('served_at');
                if (! $last || Carbon::parse($last)->lt(now()->subSeconds($hold))) {
                    continue;
                }
            }
            $name = trim((string) $o->tab_name);
            $out[] = ['order_id' => $o->id, 'number' => (string) $o->id, 'first_name' => $name !== '' ? mb_substr(explode(' ', $name)[0], 0, 20) : null, 'kind' => $st['kind'], 'current' => $st['current'], 'current_name' => $st['current_name'],
                'finished' => $st['finished'], 'steps' => $st['steps']];
        }

        return ['steps' => ['collection' => array_map(fn ($s) => ['code' => $s['code'], 'name' => $s['name']], self::steps('collection')), 'delivery' => array_map(fn ($s) => ['code' => $s['code'], 'name' => $s['name']], self::steps('delivery')),
            'quick' => array_map(fn ($s) => ['code' => $s['code'], 'name' => $s['name']], self::steps('quick'))], 'orders' => $out];
    }
}

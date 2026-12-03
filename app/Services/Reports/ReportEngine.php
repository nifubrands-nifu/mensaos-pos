<?php

namespace App\Services\Reports;

use App\Exceptions\ApiException;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\CashMovement;
use App\Models\DeletionReason;
use App\Models\FiscalReceipt;
use App\Models\HouseAccount;
use App\Models\HouseAccountEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Staff;
use App\Models\TillShift;
use App\Models\Tip;
use App\Services\Orders\TotalsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The report catalogue and the builders. Every builder returns the same shape (KPIs, charts, tables, notes) so one screen can show any report,
 * and every number comes from the order, payment, refund, till and audit ledgers; nothing here changes data.
 *
 * Money in the output is in major units (e.g. 12.50); everything inside is integer cents.
 */
class ReportEngine
{
    public const GROUPS = ['overview' => 'Overview', 'revenue' => 'Revenue', 'items' => 'Items', 'cash' => 'Payment', 'people' => 'Staff', 'control' => 'Control'];

    /** key => [group, title, what it answers, [shift code, day code], options] */
    public static function catalog(): array
    {
        $by = ['name' => 'by', 'label' => 'Group by', 'choices' => ['item' => 'Item', 'category' => 'Category', 'waiter' => 'Waiter', 'type' => 'Order type', 'place' => 'Production place'], 'default' => 'item'];

        return [
            'overview' => ['overview', 'Overview', 'How the period went: revenue, busiest hours, what sold, who sold it.', ['031', '031'], []],
            'revenue_by_type' => ['revenue', 'Revenue by payment type', 'What came in, by cash, card, mobile money and so on, with tax included and refunds taken off.', ['041', '011'], []],
            'revenue_per_hour' => ['revenue', 'Revenue per hour', 'Net sales for every hour, so you can see the rushes and the dead time.', ['042', '012'], []],
            'revenue_by_waiter' => ['revenue', 'Revenue by waiter', 'What each waiter sold, and how their guests paid.', ['013', '013'], [['name' => 'by', 'label' => 'Show payments', 'choices' => ['group' => 'By group (cash, card…)', 'type' => 'By each payment type'], 'default' => 'group']]],
            'mpesa' => ['revenue', 'M-Pesa transactions', 'Every M-Pesa payment asked for or received: STK pushes and guests paying the paybill or till, with receipt, phone, bill, cashier and outcome.', ['057', '057'], []],
            'tips' => ['revenue', 'Tips and contributions', 'Tips and charitable contributions by payment type. They are not part of sales.', ['054', '054'], []],
            'orders_by_payment' => ['revenue', 'Orders by payment type', 'Each paid order with how it was settled.', ['047', '016'], []],
            'item_sales' => ['items', 'Item sales', 'Items and modifiers sold, with discounts and surcharges applied. Free items are left out.', ['043', '023'], [$by]],
            'written_off' => ['items', 'Written-off items', 'Food and drink removed with a write-off, or given away without revenue, by reason.', ['034', '024'], []],
            'consumption' => ['items', 'Item consumption', 'Sales and write-offs together: everything that left the kitchen and bar.', ['044', '021'], [$by]],
            'shift_total' => ['cash', 'X report · shift total', 'Opening float, sales by payment type, cash in and out, and what should be in the drawer.', ['048', '048'], []],
            'full_shift' => ['cash', 'Full shift report', 'Every operation: payments, refunds, voids, write-offs, cash movements.', ['045', '045'], []],
            'account_registry' => ['cash', 'Account registry', 'Every posted receipt, one line each.', ['046', '046'], []],
            'cash_roll' => ['cash', 'Cash register roll', 'The fiscal receipts sent for these sales.', ['049', '049'], []],
            'staff_payments' => ['people', 'Payments to employees', 'Cash taken out or put in, and bills charged to staff accounts.', ['038', '038'], []],
            'staff_meals' => ['people', 'Staff meals', 'Free employee meals written off.', ['032', '032'], []],
            'chef_production' => ['people', 'Chef production', 'What each chef prepared: items marked ready, and the average time from starting to ready.', ['061', '061'], []],
            'attendance' => ['people', 'Employee attendance', 'Who clocked in and out, and for how long.', ['035', '035'], []],
            'discounts' => ['control', 'Discounts and surcharges', 'Every discount and surcharge given, by whom, and what it cost.', ['036', '036'], []],
            'sensitive' => ['control', 'Sensitive operations', 'Voids, deleted items, unpaid closes, refunds, cash without a sale.', ['037', '037'], []],
        ];
    }

    /** What the signed-in person may open: everything, minus the reports this store has switched off. */
    public static function available(): array
    {
        $off = (array) config('pos.reports.disabled', []);

        return array_filter(self::catalog(), fn ($_, $k) => ! in_array($k, $off, true), ARRAY_FILTER_USE_BOTH);
    }

    public function build(string $key, ReportContext $c, array $opt = []): array
    {
        $cat = self::available()[$key] ?? throw new ApiException('That report does not exist or is switched off.', 'NOT_FOUND', 404);
        $choice = [];
        foreach ($cat[4] as $o) {
            $v = (string) ($opt[$o['name']] ?? $o['default']);
            $choice[$o['name']] = isset($o['choices'][$v]) ? $v : $o['default'];
        }
        $part = $this->{'r_'.$key}($c, $choice);

        return [
            'key' => $key, 'title' => $cat[1], 'blurb' => $cat[2], 'code' => $cat[3][$c->scope === 'shift' ? 0 : 1], 'options' => $cat[4], 'chosen' => $choice,
            'scope' => ['key' => $c->scope, 'label' => $c->label, 'from' => $c->start->toIso8601String(), 'to' => $c->end->toIso8601String(), 'shift_id' => $c->shift?->id],
            'currency' => (string) config('pos.currency_symbol', ''), 'generated_at' => $c->local(now(), 'D j M H:i'),
            'kpis' => $part['kpis'] ?? [], 'charts' => $part['charts'] ?? [], 'tables' => $part['tables'] ?? [], 'notes' => $part['notes'] ?? [],
            'empty' => (bool) ($part['empty'] ?? false),
        ];
    }

    // ------------------------------------------------------------------ small helpers

    private static function m(int|float $cents): float
    {
        return round($cents / 100, 2);
    }

    private static function kpi(string $label, int|float|string $value, string $kind = 'money', ?string $hint = null, ?string $tone = null): array
    {
        return ['label' => $label, 'value' => $kind === 'money' ? self::m($value) : $value, 'kind' => $kind, 'hint' => $hint, 'tone' => $tone];
    }

    /** @param list<array{string, string, string}> $cols [key, label, type] with type text|money|int|qty|pct|time */
    private static function table(string $title, array $cols, array $rows, ?array $totals = null, ?string $note = null): array
    {
        return ['title' => $title, 'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text'], $cols), 'rows' => array_values($rows), 'totals' => $totals, 'note' => $note];
    }

    private static function chart(string $id, string $type, string $title, array $labels, array $series, array $opt = []): array
    {
        return ['id' => $id, 'type' => $type, 'title' => $title, 'labels' => array_values($labels), 'series' => $series] + $opt + ['money' => true, 'stacked' => false];
    }

    private static function typeLabel(Order $o): string
    {
        return ucfirst(str_replace('_', ' ', (string) ($o->order_type_code ?: $o->order_type ?: 'order')));
    }

    private static function where(Order $o): string
    {
        return $o->table?->label ? 'Table '.$o->table->label : ($o->tab_name ? 'Tab '.$o->tab_name : self::typeLabel($o));
    }

    private static function qty(float $q): float|int
    {
        return abs($q - round($q)) < 0.0005 ? (int) round($q) : round($q, 3);
    }

    /** True when the money for an order came entirely from "without revenue" payments. */
    private function withoutRevenue(ReportContext $c, array $s): bool
    {
        if ($s['total'] <= 0) {
            return false;
        }
        $wr = 0;
        foreach ($c->orderPay[$s['order']->id] ?? [] as $p) {
            $wr += ReportContext::isWithoutRevenue($p) ? TotalsService::cents($p->amount) : 0;
        }

        return $wr >= $s['total'];
    }

    /** Sales that earned money. */
    private function revenueSales(ReportContext $c): Collection
    {
        return $c->sales->reject(fn ($s) => $this->withoutRevenue($c, $s))->values();
    }

    private function refundedByOrder(ReportContext $c): Collection
    {
        return $c->refunds->groupBy('order_id')->map(fn ($r) => TotalsService::cents($r->sum('amount')));
    }

    /** Hours of the trading day in order, starting at the configured start of day. */
    private function hourOrder(ReportContext $c): array
    {
        $h0 = intdiv($c->dayStartMinutes(), 60);

        return array_map(fn ($i) => ($h0 + $i) % 24, range(0, 23));
    }

    /** @return array<string, string> item id => first category name */
    private function categories(Collection $itemIds): array
    {
        $ids = $itemIds->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        $out = [];
        foreach (DB::table('category_items')->join('categories', 'categories.id', '=', 'category_items.category_id')->whereIn('category_items.item_id', $ids)
            ->orderBy('category_items.position')->orderBy('categories.id')->get(['category_items.item_id', 'categories.name']) as $r) {
            $out[$r->item_id] ??= $r->name;
        }

        return $out;
    }

    /** Lines sold on sales that earned money. */
    private function soldLines(ReportContext $c): Collection
    {
        $rows = collect();
        foreach ($this->revenueSales($c) as $s) {
            $o = $s['order'];
            foreach ($o->items as $it) {
                $l = $s['t']['lines'][$it->id] ?? null;
                if ($it->is_modifier || $it->is_comment || ! $l) {
                    continue;
                }
                $rows->push(['item_id' => $it->item_id, 'name' => $it->name.($it->size_name ? ' ('.$it->size_name.')' : ''), 'qty' => (float) $it->qty, 'value' => TotalsService::cents($l['net_total'] ?? $l['line_total']),
                    'waiter_id' => $o->waiter_id, 'type' => self::typeLabel($o), 'order_id' => $o->id]);
            }
        }

        return $rows;
    }

    private function modifierLines(ReportContext $c): Collection
    {
        $rows = collect();
        foreach ($this->revenueSales($c) as $s) {
            foreach ($s['order']->items as $it) {
                if (! $it->is_modifier) {
                    continue;
                }
                $extra = (int) round(TotalsService::cents($it->unit_price) * max(0, (float) $it->qty - (float) $it->default_qty) * ($it->half ? 0.5 : 1));
                $rows->push(['name' => $it->name, 'qty' => (float) $it->qty, 'value' => $extra]);
            }
        }

        return $rows;
    }

    /** Write-offs: deleted lines that wrote stock off, and lines of orders given away without revenue. */
    private function writeOffLines(ReportContext $c): Collection
    {
        $db = fn ($t) => $t->copy()->setTimezone((string) config('app.timezone'));
        $q = OrderItem::onlyTrashed()->whereNotNull('write_off_type')->where('is_modifier', false)->where('deleted_at', '>=', $db($c->start))->where('deleted_at', '<', $db($c->end));
        if ($c->shift) {
            $q->where('deleted_by_staff_id', $c->shift->cashier_id);
        }
        $lines = $q->get();
        $mods = $lines->isEmpty() ? collect() : OrderItem::onlyTrashed()->whereIn('parent_id', $lines->pluck('id'))->get()->groupBy('parent_id');
        $orders = $lines->isEmpty() ? collect() : Order::whereIn('id', $lines->pluck('order_id'))->with('table')->get()->keyBy('id');
        $reasons = DeletionReason::pluck('name', 'code');
        $rows = collect();
        foreach ($lines as $it) {
            $o = $orders[$it->order_id] ?? null;
            $extra = 0;
            foreach ($mods[$it->id] ?? [] as $m) {
                $extra += (int) round(TotalsService::cents($m->unit_price) * max(0, (float) $m->qty - (float) $m->default_qty) * ($m->half ? 0.5 : 1));
            }
            $bearer = match ($it->write_off_type) {
                'waiter' => 'Waiter: '.$c->name((int) $it->cost_bearer_staff_id ?: ($o?->waiter_id)),
                'employee' => 'Employee: '.$c->name((int) $it->cost_bearer_staff_id),
                default => 'House',
            };
            $rows->push(['at' => $it->deleted_at, 'order_id' => $it->order_id, 'where' => $o ? self::where($o) : '', 'item_id' => $it->item_id, 'name' => $it->name, 'qty' => (float) $it->qty,
                'value' => (int) round(TotalsService::cents($it->unit_price) * (float) $it->qty) + $extra, 'reason' => $reasons[$it->delete_reason_code] ?? ($it->delete_reason_code ?: 'No reason code'),
                'comment' => (string) $it->delete_comment, 'bearer' => $bearer, 'bearer_type' => (string) $it->write_off_type, 'bearer_id' => $it->cost_bearer_staff_id, 'by' => $c->name($it->deleted_by_staff_id),
                'waiter_id' => $o?->waiter_id, 'type' => $o ? self::typeLabel($o) : '']);
        }
        foreach ($c->sales as $s) {
            if (! $this->withoutRevenue($c, $s)) {
                continue;
            }
            $o = $s['order'];
            $acct = (string) ($c->orderPay[$o->id]->first(fn ($p) => ReportContext::isWithoutRevenue($p))->tender_label ?? 'Without revenue');
            foreach ($o->items as $it) {
                $l = $s['t']['lines'][$it->id] ?? null;
                if ($it->is_modifier || $it->is_comment || ! $l) {
                    continue;
                }
                $rows->push(['at' => $o->closed_at, 'order_id' => $o->id, 'where' => self::where($o), 'item_id' => $it->item_id, 'name' => $it->name, 'qty' => (float) $it->qty, 'value' => TotalsService::cents($l['line_total']),
                    'reason' => 'Without revenue', 'comment' => $acct, 'bearer' => 'House', 'bearer_type' => 'house', 'bearer_id' => null, 'by' => $c->name($o->closed_by_staff_id), 'waiter_id' => $o->waiter_id, 'type' => self::typeLabel($o)]);
            }
        }

        return $rows->sortBy(fn ($r) => $r['at']?->getTimestamp())->values();
    }

    /** Group rows ["name", qty, value] by the chosen dimension. */
    /** item id => production place name */
    private function places(Collection $itemIds): array
    {
        $ids = $itemIds->filter()->unique()->values();

        return $ids->isEmpty() ? [] : DB::table('items')->join('production_places', 'production_places.id', '=', 'items.production_place_id')->whereIn('items.id', $ids)->pluck('production_places.name', 'items.id')->all();
    }

    private function groupBy(ReportContext $c, Collection $rows, string $by, array $cats): Collection
    {
        $places = $by === 'place' ? $this->places($rows->pluck('item_id')) : [];
        $label = function (array $r) use ($by, $c, $cats, $places) {
            return match ($by) {
                'category' => $cats[$r['item_id'] ?? 0] ?? 'No category',
                'waiter' => $c->name($r['waiter_id'] ?? null),
                'type' => $r['type'] ?: '—',
                'place' => $places[$r['item_id'] ?? 0] ?? 'No production place',
                default => $r['name'],
            };
        };

        return $rows->groupBy(fn ($r) => $label($r))->map(fn ($g, $name) => ['name' => (string) $name, 'qty' => self::qty((float) $g->sum('qty')), 'value' => (int) $g->sum('value'), 'lines' => $g->count()]);
    }

    private function share(Collection $rows, int $top = 6): array
    {
        $sorted = $rows->sortByDesc('value')->values();
        $head = $sorted->take($top);
        $rest = (int) $sorted->slice($top)->sum('value');
        $labels = $head->pluck('name')->all();
        $data = $head->map(fn ($r) => self::m($r['value']))->all();
        if ($rest > 0) {
            $labels[] = 'Everything else';
            $data[] = self::m($rest);
        }

        return [$labels, $data];
    }

    // ------------------------------------------------------------------ revenue

    private function paymentRows(ReportContext $c): array
    {
        $refunds = $c->refunds->groupBy('plugin_id');
        $rows = [];
        $wr = [];
        foreach ($c->payments->groupBy(fn ($p) => $p->plugin_id.'|'.$p->tender_label) as $g) {
            $p = $g->first();
            $sales = TotalsService::cents($g->sum('amount'));
            $row = ['name' => $p->tender_label ?: $p->plugin_id, 'plugin' => $p->plugin_id, 'orders' => $g->pluck('order_id')->unique()->count(), 'sales' => $sales, 'refunds' => 0, 'net' => $sales];
            ReportContext::isWithoutRevenue($p) ? $wr[] = $row : $rows[] = $row;
        }
        // refunds belong to the tender they went back through; charge them to the first row of that plugin
        foreach ($refunds as $plugin => $g) {
            $amt = TotalsService::cents($g->sum('amount'));
            $i = collect($rows)->search(fn ($r) => $r['plugin'] === $plugin);
            if ($i === false) {
                $rows[] = ['name' => (string) ($g->first()->method ?: $plugin), 'plugin' => $plugin, 'orders' => 0, 'sales' => 0, 'refunds' => 0, 'net' => 0];
                $i = array_key_last($rows);
            }
            $rows[$i]['refunds'] += $amt;
            $rows[$i]['net'] -= $amt;
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);

        return [$rows, $wr];
    }

    private function r_revenue_by_type(ReportContext $c, array $o): array
    {
        [$rows, $wr] = $this->paymentRows($c);
        $sales = array_sum(array_column($rows, 'sales'));
        $ref = array_sum(array_column($rows, 'refunds'));
        $net = $sales - $ref;
        $orders = $c->payments->reject(fn ($p) => ReportContext::isWithoutRevenue($p))->pluck('order_id')->unique()->count();
        $money = fn (array $rs) => array_map(fn ($r) => ['name' => $r['name'], 'orders' => $r['orders'], 'sales' => self::m($r['sales']), 'refunds' => self::m($r['refunds']), 'net' => self::m($r['net']), 'share' => $net > 0 ? round($r['net'] / $net * 100, 1) : 0], $rs);
        $tables = [self::table('Revenue by payment type (tax included)', [['name', 'Payment type', 'text'], ['orders', 'Orders', 'int'], ['sales', 'Taken', 'money'], ['refunds', 'Refunded', 'money'], ['net', 'Net', 'money'], ['share', 'Share', 'pct']],
            $money($rows), ['name' => 'Total', 'orders' => $orders, 'sales' => self::m($sales), 'refunds' => self::m($ref), 'net' => self::m($net), 'share' => $net > 0 ? 100 : 0])];
        if ($wr) {
            $tables[] = self::table('Without revenue (not counted above)', [['name', 'Account', 'text'], ['orders', 'Orders', 'int'], ['sales', 'Value given away', 'money']], array_map(fn ($r) => ['name' => $r['name'], 'orders' => $r['orders'], 'sales' => self::m($r['sales'])], $wr));
        }
        $pos = array_values(array_filter($rows, fn ($r) => $r['net'] > 0));

        return [
            'empty' => ! $rows && ! $wr,
            'kpis' => [self::kpi('Net revenue', $net, 'money', 'tax included, refunds taken off', 'good'), self::kpi('Paid orders', $orders, 'int'), self::kpi('Average per order', $orders ? intdiv($sales, $orders) : 0, 'money'), self::kpi('Refunded', $ref, 'money', null, $ref > 0 ? 'warn' : null)],
            'charts' => $pos ? [self::chart('mix', 'doughnut', 'How guests paid', array_column($pos, 'name'), [['name' => 'Net', 'data' => array_map(fn ($r) => self::m($r['net']), $pos)]])] : [],
            'tables' => $tables,
        ];
    }

    private function r_revenue_per_hour(ReportContext $c, array $o): array
    {
        $sales = $this->revenueSales($c);
        $by = [];
        foreach ($sales as $s) {
            $h = (int) $c->local($s['order']->closed_at, 'G');
            $by[$h] ??= ['orders' => 0, 'guests' => 0, 'net' => 0];
            $by[$h]['orders']++;
            $by[$h]['guests'] += (int) $s['order']->guest_count;
            $by[$h]['net'] += $s['total'] - $s['tax'];
        }
        $hours = array_values(array_filter($this->hourOrder($c), fn ($h) => isset($by[$h])));
        $span = [];
        if ($hours) {
            $all = $this->hourOrder($c);
            $span = array_slice($all, array_search($hours[0], $all, true), array_search(end($hours), $all, true) - array_search($hours[0], $all, true) + 1);
        }
        $rows = array_map(fn ($h) => ['hour' => sprintf('%02d:00', $h), 'orders' => $by[$h]['orders'] ?? 0, 'guests' => $by[$h]['guests'] ?? 0, 'net' => self::m($by[$h]['net'] ?? 0), 'avg' => self::m(isset($by[$h]) ? intdiv($by[$h]['net'], max(1, $by[$h]['orders'])) : 0)], $span);
        $net = array_sum(array_column($by, 'net'));
        uasort($by, fn ($a, $b) => $b['net'] <=> $a['net']);
        $peak = $by ? array_key_first($by) : null;

        return [
            'empty' => ! $sales->count(),
            'kpis' => [self::kpi('Net sales', $net, 'money', 'tax not included', 'good'), self::kpi('Orders', $sales->count(), 'int'), self::kpi('Busiest hour', $peak === null ? '—' : sprintf('%02d:00', $peak), 'text', $peak === null ? null : 'highest net sales'),
                self::kpi('Guests', (int) array_sum(array_column($by, 'guests')), 'int')],
            'charts' => $rows ? [self::chart('hours', 'bar', 'Net sales by hour', array_column($rows, 'hour'), [['name' => 'Net sales', 'data' => array_column($rows, 'net')]])] : [],
            'tables' => [self::table('Hour by hour', [['hour', 'Hour', 'text'], ['orders', 'Orders', 'int'], ['guests', 'Guests', 'int'], ['net', 'Net sales', 'money'], ['avg', 'Average order', 'money']], $rows,
                ['hour' => 'Total', 'orders' => $sales->count(), 'guests' => (int) array_sum(array_column($by, 'guests')), 'net' => self::m($net), 'avg' => self::m($sales->count() ? intdiv($net, $sales->count()) : 0)])],
            'notes' => ['Net sales are the bill without tax. An order is counted in the hour it was closed.'],
        ];
    }

    private function r_revenue_by_waiter(ReportContext $c, array $o): array
    {
        $byType = $o['by'] === 'type';
        $refunded = $this->refundedByOrder($c);
        $cols = [];
        $waiters = [];
        foreach ($this->revenueSales($c) as $s) {
            $ord = $s['order'];
            $w = &$waiters[(int) $ord->waiter_id];
            $w ??= ['bills' => 0, 'net' => 0, 'pay' => []];
            $w['bills']++;
            $w['net'] += $s['total'] - ($refunded[$ord->id] ?? 0);
            foreach ($c->orderPay[$ord->id] ?? [] as $p) {
                $k = $byType ? ($p->tender_label ?: $p->plugin_id) : ucfirst((string) ($p->method ?: 'other'));
                $cols[$k] = true;
                $w['pay'][$k] = ($w['pay'][$k] ?? 0) + TotalsService::cents($p->amount);
            }
            unset($w);
        }
        $keys = array_keys($cols);
        sort($keys);
        $rows = [];
        foreach ($waiters as $id => $w) {
            $row = ['waiter' => $c->name($id), 'bills' => $w['bills'], 'net' => self::m($w['net'])];
            foreach ($keys as $i => $k) {
                $row['p'.$i] = self::m($w['pay'][$k] ?? 0);
            }
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => $b['net'] <=> $a['net']);
        $tot = ['waiter' => 'Total', 'bills' => array_sum(array_column($rows, 'bills')), 'net' => round(array_sum(array_column($rows, 'net')), 2)];
        foreach ($keys as $i => $k) {
            $tot['p'.$i] = round(array_sum(array_column($rows, 'p'.$i)), 2);
        }
        $tcols = [['waiter', 'Waiter', 'text'], ['bills', 'Bills', 'int']];
        foreach ($keys as $i => $k) {
            $tcols[] = ['p'.$i, $k, 'money'];
        }
        $tcols[] = ['net', 'Net revenue', 'money'];
        $series = [];
        foreach ($keys as $i => $k) {
            $series[] = ['name' => $k, 'data' => array_column($rows, 'p'.$i)];
        }

        return [
            'empty' => ! $rows,
            'kpis' => [self::kpi('Net revenue', (int) round(array_sum(array_column($rows, 'net')) * 100), 'money', 'refunds taken off', 'good'), self::kpi('Bills', (int) $tot['bills'], 'int'), self::kpi('Waiters', count($rows), 'int'),
                self::kpi('Best seller', $rows[0]['waiter'] ?? '—', 'text', $rows ? 'highest net revenue' : null)],
            'charts' => $rows ? [self::chart('waiters', 'bar', 'Sales by waiter, by how guests paid', array_column($rows, 'waiter'), $series, ['stacked' => true])] : [],
            'tables' => [self::table('Revenue by waiter (tax included)', $tcols, $rows, $tot)],
            'notes' => ['A waiter is whoever opened the order, even if someone else took the payment. A refunded order reduces revenue but still counts as a bill.'],
        ];
    }

    /** Live tips in the report's scope: those taken on the shift's till, or recorded in the period. */
    private function tipsIn(ReportContext $c): \Illuminate\Support\Collection
    {
        $q = Tip::live();
        if ($c->shift) {
            $q->where('shift_id', $c->shift->id);
        } else {
            $z = (string) config('app.timezone');
            $q->where('created_at', '>=', $c->start->copy()->setTimezone($z))->where('created_at', '<', $c->end->copy()->setTimezone($z));
        }

        return $q->orderBy('id')->get();
    }

    /** One row per payment type, tips and contributions side by side. @return list<array<string, mixed>> */
    private function tipRows(\Illuminate\Support\Collection $tips): array
    {
        return $tips->groupBy('tender_label')->map(function ($g, $label) {
            $t = (int) round($g->where('kind', 'tip')->sum('amount') * 100);
            $ch = (int) round($g->where('kind', 'charity')->sum('amount') * 100);

            return ['name' => (string) $label, 'count' => $g->count(), 'tips' => self::m($t), 'charity' => self::m($ch), 'total' => self::m($t + $ch)];
        })->sortByDesc('total')->values()->all();
    }

    private function r_tips(ReportContext $c, array $o): array
    {
        $tips = $this->tipsIn($c);
        $rows = $this->tipRows($tips);
        $t = (int) round($tips->where('kind', 'tip')->sum('amount') * 100);
        $ch = (int) round($tips->where('kind', 'charity')->sum('amount') * 100);

        return [
            'empty' => ! $rows,
            'kpis' => [self::kpi('Tips', $t, 'money', null, 'good'), self::kpi('Charitable contributions', $ch, 'money'), self::kpi('Total', $t + $ch, 'money')],
            'charts' => $rows ? [self::chart('tips', 'doughnut', 'By payment type', array_column($rows, 'name'), [['name' => 'Total', 'data' => array_column($rows, 'total')]])] : [],
            'tables' => [self::table('By payment type', [['name', 'Payment type', 'text'], ['count', 'Entries', 'int'], ['tips', 'Tips', 'money'], ['charity', 'Charity', 'money'], ['total', 'Total', 'money']], $rows,
                ['name' => 'TOTAL', 'count' => $tips->count(), 'tips' => self::m($t), 'charity' => self::m($ch), 'total' => self::m($t + $ch)])],
            'notes' => ['Tips are shown by the way the guest paid. They are not added to sales, tax or the cash drawer\'s expected amount. Cancelled entries are left out.'],
        ];
    }

    private function r_chef_production(ReportContext $c, array $o): array
    {
        $z = (string) config('app.timezone');
        $lines = \App\Models\OrderItem::where('is_modifier', false)->where('is_comment', false)->whereNotNull('chef_id')->whereNotNull('ready_at')
            ->where('ready_at', '>=', $c->start->copy()->setTimezone($z))->where('ready_at', '<', $c->end->copy()->setTimezone($z))->get();
        $names = \App\Models\Staff::whereIn('id', $lines->pluck('chef_id')->unique())->pluck('name', 'id');
        $avg = fn ($g) => ($w = $g->filter(fn ($l) => $l->cooking_at && $l->ready_at->gte($l->cooking_at))) ->isEmpty() ? '—' : number_format($w->avg(fn ($l) => $l->cooking_at->diffInSeconds($l->ready_at)) / 60, 1).' min';
        $qty = fn ($g) => rtrim(rtrim(number_format((float) $g->sum('qty'), 3, '.', ''), '0'), '.');
        $rows = $lines->groupBy('chef_id')->map(fn ($g, $id) => ['name' => (string) ($names[$id] ?? 'Chef '.$id), 'lines' => $g->count(), 'qty' => $qty($g), 'avg' => $avg($g)])->sortByDesc('lines')->values()->all();
        $items = $lines->groupBy(fn ($l) => ($names[$l->chef_id] ?? '?').'|'.$l->name)->map(fn ($g) => ['name' => ($names[$g[0]->chef_id] ?? '?'), 'item' => $g[0]->name, 'qty' => $qty($g), 'avg' => $avg($g)])
            ->sortBy([['name', 'asc'], ['item', 'asc']])->values()->all();

        return [
            'empty' => ! $rows,
            'kpis' => [self::kpi('Chefs', count($rows), 'int'), self::kpi('Items prepared', $lines->count(), 'int', null, 'good')],
            'charts' => $rows ? [self::chart('chefs', 'bar', 'Items prepared by chef', array_column($rows, 'name'), [['name' => 'Items', 'data' => array_column($rows, 'lines')]], ['money' => false])] : [],
            'tables' => [self::table('By chef', [['name', 'Chef', 'text'], ['lines', 'Items', 'int'], ['qty', 'Quantity', 'text'], ['avg', 'Average time to ready', 'text']], $rows),
                self::table('By chef and item', [['name', 'Chef', 'text'], ['item', 'Item', 'text'], ['qty', 'Quantity', 'text'], ['avg', 'Average time to ready', 'text']], $items)],
            'notes' => ['Counted when an item is marked ready. The time runs from the chef starting it. Items prepared without a chef (when none is required) are not listed.'],
        ];
    }

    private function r_orders_by_payment(ReportContext $c, array $o): array
    {
        $rows = [];
        $mix = [];
        foreach ($this->revenueSales($c) as $s) {
            $ord = $s['order'];
            $pays = $c->orderPay[$ord->id] ?? collect();
            foreach ($pays as $p) {
                $mix[$p->tender_label ?: $p->plugin_id] = ($mix[$p->tender_label ?: $p->plugin_id] ?? 0) + TotalsService::cents($p->amount);
            }
            $rows[] = ['order' => '#'.$ord->id, 'at' => $c->local($ord->closed_at, 'j M H:i'), 'where' => self::where($ord), 'waiter' => $c->name($ord->waiter_id), 'total' => self::m($s['total']),
                'paid_with' => $pays->map(fn ($p) => ($p->tender_label ?: $p->plugin_id).' '.TotalsService::fmt(TotalsService::cents($p->amount)))->implode(', ') ?: '—'];
        }
        arsort($mix);

        return [
            'empty' => ! $rows,
            'kpis' => [self::kpi('Orders', count($rows), 'int'), self::kpi('Total', (int) round(array_sum(array_column($rows, 'total')) * 100), 'money', null, 'good')],
            'charts' => $mix ? [self::chart('mix', 'doughnut', 'Money by payment type', array_keys($mix), [['name' => 'Taken', 'data' => array_map(fn ($v) => self::m($v), array_values($mix))]])] : [],
            'tables' => [self::table('Paid orders', [['order', 'Order', 'text'], ['at', 'Closed', 'text'], ['where', 'Where', 'text'], ['waiter', 'Waiter', 'text'], ['total', 'Total', 'money'], ['paid_with', 'Paid with', 'text']], $rows,
                ['order' => 'Total', 'total' => round(array_sum(array_column($rows, 'total')), 2)])],
        ];
    }

    private function r_mpesa(ReportContext $c, array $o): array
    {
        $rows = \App\Models\Payment::whereIn('plugin_id', ['mpesa-daraja', 'mpesa-c2b', 'mpesa-qr'])->whereBetween('created_at', [$c->start, $c->end])->orderBy('id')->get();
        $ok = $rows->where('status', \App\Models\Payment::SUCCEEDED);
        $label = ['succeeded' => 'Paid', 'pending' => 'Waiting', 'failed' => 'Failed', 'cancelled' => 'Cancelled'];
        $table = $rows->map(fn ($p) => ['at' => $c->local($p->created_at, 'j M H:i'), 'order' => '#'.$p->order_id, 'how' => ['mpesa-c2b' => 'Guest paid (C2B)', 'mpesa-qr' => 'Guest scanned QR'][$p->plugin_id] ?? 'STK push', 'receipt' => $p->receipt ?: '—',
            'phone' => $p->payer ?: (in_array($p->plugin_id, ['mpesa-c2b', 'mpesa-qr'], true) ? ($p->reference ?: '—') : '—'), 'cashier' => $c->name($p->staff_id), 'amount' => self::m(TotalsService::cents($p->amount)),
            'status' => ($label[$p->status] ?? $p->status).(isset($p->meta['overpaid']) ? ' (guest overpaid '.$p->meta['overpaid'].')' : '').(isset($p->meta['underpaid']) ? ' (short by '.$p->meta['underpaid'].')' : ''), 'note' => (string) ($p->status === 'failed' ? $p->message : '')])->all();

        return [
            'empty' => ! $rows->count(),
            'kpis' => [self::kpi('Received by M-Pesa', TotalsService::cents($ok->sum('amount')), 'money', null, 'good'), self::kpi('Payments', $ok->count(), 'int'),
                self::kpi('Failed or cancelled', $rows->whereIn('status', ['failed', 'cancelled'])->count(), 'int', null, $rows->whereIn('status', ['failed', 'cancelled'])->count() ? 'warn' : null),
                self::kpi('Still waiting', $rows->where('status', 'pending')->count(), 'int')],
            'tables' => [self::table('M-Pesa payments', [['at', 'Time', 'text'], ['order', 'Order', 'text'], ['how', 'How', 'text'], ['receipt', 'Receipt', 'text'], ['phone', 'Phone / account', 'text'], ['cashier', 'Cashier', 'text'], ['amount', 'Amount', 'money'], ['status', 'Status', 'text'], ['note', 'Note', 'text']],
                $table, ['at' => 'Received', 'amount' => self::m(TotalsService::cents($ok->sum('amount')))])],
            'notes' => ['Payments the guest made to the paybill that no bill has claimed yet are listed in the Back Office under M-Pesa.'],
        ];
    }

    // ------------------------------------------------------------------ items

    private function r_item_sales(ReportContext $c, array $o): array
    {
        $lines = $this->soldLines($c);
        $cats = $this->categories($lines->pluck('item_id'));
        $groups = $this->groupBy($c, $lines, $o['by'], $cats)->sortByDesc('value')->values();
        $total = (int) $lines->sum('value');
        $titles = ['item' => 'Item', 'category' => 'Category', 'waiter' => 'Waiter', 'type' => 'Order type', 'place' => 'Production place'];
        $fmt = fn ($r) => ['name' => $r['name'], 'qty' => $r['qty'], 'value' => self::m($r['value']), 'share' => $total > 0 ? round($r['value'] / $total * 100, 1) : 0];
        $tables = [self::table('Sales by '.strtolower($titles[$o['by']]), [['name', $titles[$o['by']], 'text'], ['qty', 'Quantity', 'qty'], ['value', 'Revenue', 'money'], ['share', 'Share', 'pct']], $groups->map($fmt)->all(),
            ['name' => 'Total', 'qty' => self::qty((float) $lines->sum('qty')), 'value' => self::m($total), 'share' => $total > 0 ? 100 : 0])];
        if ($o['by'] !== 'item') {
            $items = $this->groupBy($c, $lines, 'item', $cats)->sortByDesc('value')->values();
            $tables[] = self::table('Every item', [['name', 'Item', 'text'], ['qty', 'Quantity', 'qty'], ['value', 'Revenue', 'money'], ['share', 'Share', 'pct']], $items->map($fmt)->all());
        }
        $mods = $this->modifierLines($c)->groupBy('name')->map(fn ($g, $n) => ['name' => (string) $n, 'qty' => self::qty((float) $g->sum('qty')), 'value' => self::m((int) $g->sum('value'))])->sortByDesc('qty')->values()->all();
        if ($mods) {
            $tables[] = self::table('Modifiers', [['name', 'Modifier', 'text'], ['qty', 'Quantity', 'qty'], ['value', 'Extra charged', 'money']], $mods, null, 'Their extra charge is already inside the item revenue above.');
        }
        $top = $groups->take(10);
        [$sl, $sd] = $this->share($groups);
        $orderAdj = $c->sales->reject(fn ($s) => $this->withoutRevenue($c, $s))->sum('total') - $total;

        return [
            'empty' => $lines->isEmpty(),
            'kpis' => [self::kpi('Item revenue', $total, 'money', 'after item discounts', 'good'), self::kpi('Units sold', self::qty((float) $lines->sum('qty')), 'int'), self::kpi('Best seller', $top->first()['name'] ?? '—', 'text', $top->first() ? 'by revenue' : null),
                self::kpi('Kinds sold', $this->groupBy($c, $lines, 'item', $cats)->count(), 'int')],
            'charts' => $groups->isEmpty() ? [] : [self::chart('top', 'hbar', 'Top '.strtolower($titles[$o['by']]).'s by revenue', $top->pluck('name')->all(), [['name' => 'Revenue', 'data' => $top->map(fn ($r) => self::m($r['value']))->all()]]),
                self::chart('share', 'doughnut', 'Share of revenue', $sl, [['name' => 'Revenue', 'data' => $sd]])],
            'notes' => ['Free items (paid without revenue) are not included; see Written-off items.', 'Revenue is after item-level discounts. Order-level discounts, surcharges, tax and rounding make up the difference of '.TotalsService::fmt((int) $orderAdj).' to the bills.'],
            'tables' => $tables,
        ];
    }

    private function r_written_off(ReportContext $c, array $o): array
    {
        $rows = $this->writeOffLines($c);
        $by = $rows->groupBy('reason')->map(fn ($g, $r) => ['reason' => (string) $r, 'lines' => $g->count(), 'qty' => self::qty((float) $g->sum('qty')), 'value' => self::m((int) $g->sum('value'))])->sortByDesc('value')->values();
        $total = (int) $rows->sum('value');
        $detail = $rows->map(fn ($r) => ['at' => $c->local($r['at'], 'j M H:i'), 'order' => '#'.$r['order_id'], 'name' => $r['name'], 'qty' => self::qty($r['qty']), 'value' => self::m($r['value']), 'reason' => $r['reason'], 'comment' => $r['comment'], 'bearer' => $r['bearer'], 'by' => $r['by']])->all();

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Written off', $total, 'money', 'at menu price', $total > 0 ? 'warn' : null), self::kpi('Lines', $rows->count(), 'int'), self::kpi('Biggest reason', $by->first()['reason'] ?? '—', 'text')],
            'charts' => $by->isEmpty() ? [] : [self::chart('reasons', 'doughnut', 'Write-offs by reason', $by->pluck('reason')->all(), [['name' => 'Value', 'data' => $by->pluck('value')->all()]])],
            'tables' => [self::table('By reason', [['reason', 'Reason', 'text'], ['lines', 'Lines', 'int'], ['qty', 'Quantity', 'qty'], ['value', 'Value', 'money']], $by->all(), ['reason' => 'Total', 'lines' => $rows->count(), 'qty' => self::qty((float) $rows->sum('qty')), 'value' => self::m($total)]),
                self::table('Every line', [['at', 'When', 'text'], ['order', 'Order', 'text'], ['name', 'Item', 'text'], ['qty', 'Qty', 'qty'], ['value', 'Value', 'money'], ['reason', 'Reason', 'text'], ['comment', 'Comment', 'text'], ['bearer', 'Cost carried by', 'text'], ['by', 'Removed by', 'text']], $detail)],
            'notes' => ['Items taken off an order without a write-off are not here. Orders paid with a complimentary account are listed as "Without revenue", at menu price.'],
        ];
    }

    private function r_consumption(ReportContext $c, array $o): array
    {
        $sold = $this->soldLines($c);
        $off = $this->writeOffLines($c);
        $cats = $this->categories($sold->pluck('item_id')->merge($off->pluck('item_id')));
        $a = $this->groupBy($c, $sold, $o['by'], $cats);
        $b = $this->groupBy($c, $off, $o['by'], $cats);
        $rows = [];
        foreach ($a->keys()->merge($b->keys())->unique() as $k) {
            $rows[] = ['name' => (string) $k, 'sold' => $a[$k]['qty'] ?? 0, 'sold_value' => self::m($a[$k]['value'] ?? 0), 'off' => $b[$k]['qty'] ?? 0, 'off_value' => self::m($b[$k]['value'] ?? 0), 'total' => self::qty((float) (($a[$k]['qty'] ?? 0) + ($b[$k]['qty'] ?? 0)))];
        }
        usort($rows, fn ($x, $y) => $y['total'] <=> $x['total']);
        $titles = ['item' => 'Item', 'category' => 'Category', 'waiter' => 'Waiter', 'type' => 'Order type', 'place' => 'Production place'];
        $top = array_slice($rows, 0, 10);

        return [
            'empty' => ! $rows,
            'kpis' => [self::kpi('Units out', self::qty((float) ($sold->sum('qty') + $off->sum('qty'))), 'int', 'sold and written off'), self::kpi('Sold', self::qty((float) $sold->sum('qty')), 'int'), self::kpi('Written off', self::qty((float) $off->sum('qty')), 'int', null, $off->isNotEmpty() ? 'warn' : null),
                self::kpi('Write-off share', ($sold->sum('qty') + $off->sum('qty')) > 0 ? round($off->sum('qty') / ($sold->sum('qty') + $off->sum('qty')) * 100, 1).'%' : '0%', 'text', 'of everything that left')],
            'charts' => $top ? [self::chart('top', 'hbar', 'Most consumed', array_column($top, 'name'), [['name' => 'Sold', 'data' => array_column($top, 'sold')], ['name' => 'Written off', 'data' => array_column($top, 'off')]], ['money' => false, 'stacked' => true])] : [],
            'tables' => [self::table('Consumption by '.strtolower($titles[$o['by']]), [['name', $titles[$o['by']], 'text'], ['sold', 'Sold', 'qty'], ['sold_value', 'Sales value', 'money'], ['off', 'Written off', 'qty'], ['off_value', 'Write-off value', 'money'], ['total', 'Total out', 'qty']], $rows,
                ['name' => 'Total', 'sold' => self::qty((float) $sold->sum('qty')), 'sold_value' => self::m((int) $sold->sum('value')), 'off' => self::qty((float) $off->sum('qty')), 'off_value' => self::m((int) $off->sum('value')), 'total' => self::qty((float) ($sold->sum('qty') + $off->sum('qty')))])],
        ];
    }

    // ------------------------------------------------------------------ cash register

    private function cashFigures(ReportContext $c): array
    {
        $cash = $c->payments->where('method', 'cash');
        $cashSales = TotalsService::cents($cash->sum('amount'));
        $cashRefunds = TotalsService::cents($c->refunds->where('method', 'cash')->sum('amount'));
        $mv = $c->shift ? CashMovement::where('shift_id', $c->shift->id)->get() : collect();

        return ['cash_sales' => $cashSales, 'cash_refunds' => $cashRefunds, 'deposits' => TotalsService::cents($mv->where('type', 'deposit')->sum('amount')), 'withdrawals' => TotalsService::cents($mv->where('type', 'withdrawal')->sum('amount')),
            'no_sales' => $mv->where('type', 'no_sale')->count(), 'movements' => $mv];
    }

    private function r_shift_total(ReportContext $c, array $o): array
    {
        [$pays, $wr] = $this->paymentRows($c);
        $net = array_sum(array_column($pays, 'net'));
        $payTable = self::table('Sales by payment type', [['name', 'Payment type', 'text'], ['orders', 'Orders', 'int'], ['sales', 'Taken', 'money'], ['refunds', 'Refunded', 'money'], ['net', 'Net', 'money']],
            array_map(fn ($r) => ['name' => $r['name'], 'orders' => $r['orders'], 'sales' => self::m($r['sales']), 'refunds' => self::m($r['refunds']), 'net' => self::m($r['net'])], $pays),
            ['name' => 'Total', 'orders' => $c->payments->reject(fn ($p) => ReportContext::isWithoutRevenue($p))->pluck('order_id')->unique()->count(), 'sales' => self::m(array_sum(array_column($pays, 'sales'))), 'refunds' => self::m(array_sum(array_column($pays, 'refunds'))), 'net' => self::m($net)]);
        $off = $this->writeOffLines($c)->groupBy('reason')->map(fn ($g, $r) => ['reason' => (string) $r, 'lines' => $g->count(), 'value' => self::m((int) $g->sum('value'))])->values()->all();
        $tables = [$payTable];
        $tipList = $this->tipsIn($c);
        if ($tipList->isNotEmpty()) {
            $tr = $this->tipRows($tipList);
            $tables[] = self::table('Tips and contributions (not in sales)', [['name', 'Payment type', 'text'], ['tips', 'Tips', 'money'], ['charity', 'Charity', 'money'], ['total', 'Total', 'money']], $tr,
                ['name' => 'TOTAL', 'tips' => round(array_sum(array_column($tr, 'tips')), 2), 'charity' => round(array_sum(array_column($tr, 'charity')), 2), 'total' => round(array_sum(array_column($tr, 'total')), 2)]);
        }
        if ($off) {
            $tables[] = self::table('Write-offs by reason', [['reason', 'Reason', 'text'], ['lines', 'Lines', 'int'], ['value', 'Value', 'money']], $off);
        }
        if (! $c->shift) {
            $shifts = TillShift::where(fn ($q) => $q->whereBetween('opened_at', [$c->start->copy()->setTimezone(config('app.timezone')), $c->end->copy()->setTimezone(config('app.timezone'))]))->orderBy('opened_at')->get();
            $names = Staff::whereIn('id', $shifts->pluck('cashier_id'))->pluck('name', 'id');
            $rows = $shifts->map(fn ($s) => ['shift' => '#'.$s->id, 'cashier' => $names[$s->cashier_id] ?? '—', 'opened' => $c->local($s->opened_at, 'j M H:i'), 'closed' => $s->closed_at ? $c->local($s->closed_at, 'j M H:i') : 'open',
                'opening' => (float) $s->opening_float, 'expected' => $s->expected_cash === null ? null : (float) $s->expected_cash, 'counted' => $s->counted_cash === null ? null : (float) $s->counted_cash, 'variance' => $s->variance === null ? null : (float) $s->variance])->all();
            $tables[] = self::table('Till shifts that started in this period', [['shift', 'Shift', 'text'], ['cashier', 'Cashier', 'text'], ['opened', 'Opened', 'text'], ['closed', 'Closed', 'text'], ['opening', 'Opening float', 'money'], ['expected', 'Expected', 'money'], ['counted', 'Counted', 'money'], ['variance', 'Variance', 'money']], $rows);
            $var = array_filter(array_column($rows, 'variance'), fn ($v) => $v !== null);

            return ['empty' => ! $pays && ! $rows, 'kpis' => [self::kpi('Net revenue', $net, 'money', null, 'good'), self::kpi('Shifts', count($rows), 'int'), self::kpi('Total variance', (int) round(array_sum($var) * 100), 'money', 'counted minus expected', array_sum($var) < 0 ? 'bad' : null)],
                'charts' => $rows ? [self::chart('var', 'bar', 'Variance by shift', array_map(fn ($r) => $r['shift'].' '.$r['cashier'], $rows), [['name' => 'Variance', 'data' => array_map(fn ($r) => $r['variance'] ?? 0, $rows)]])] : [], 'tables' => $tables];
        }
        $f = $this->cashFigures($c);
        $open = (int) round((float) $c->shift->opening_float * 100);
        $expected = $c->shift->status === 'closed' && $c->shift->expected_cash !== null ? TotalsService::cents($c->shift->expected_cash) : $open + $f['cash_sales'] + $f['deposits'] - $f['cash_refunds'] - $f['withdrawals'];
        $live = Order::whereIn('status', Order::LIVE)->where('waiter_id', $c->shift->cashier_id)->with('items', 'discounts')->get();
        $liveCents = 0;
        $tt = new TotalsService;
        foreach ($live as $ord) {
            $liveCents += TotalsService::cents($tt->forOrder($ord)['total']);
        }
        $drawer = [['line' => 'Opening float', 'amount' => self::m($open)], ['line' => 'Cash sales', 'amount' => self::m($f['cash_sales'])], ['line' => 'Cash put in', 'amount' => self::m($f['deposits'])],
            ['line' => 'Cash refunds', 'amount' => self::m(-$f['cash_refunds'])], ['line' => 'Cash taken out', 'amount' => self::m(-$f['withdrawals'])], ['line' => 'Should be in the drawer', 'amount' => self::m($expected)]];
        if ($c->shift->counted_cash !== null) {
            $drawer[] = ['line' => 'Counted at closing', 'amount' => (float) $c->shift->counted_cash];
            $drawer[] = ['line' => 'Difference', 'amount' => (float) $c->shift->variance];
        }
        if ($c->shift->status === 'closed') {
            $counts = \App\Models\TillShiftCount::where('shift_id', $c->shift->id)->orderBy('attempt')->get();
            $var = TotalsService::cents($c->shift->variance);
            $verdict = $c->shift->count_result === 'short' ? 'SHORTAGE '.TotalsService::fmt(abs($var)).' (charged to the cashier\'s staff account)' : ($c->shift->count_result === 'over' ? 'SURPLUS '.TotalsService::fmt($var).' (held in Money to be accounted for)' : 'EXACT: the count matched');
            $tables[] = self::table('Cash count at closing', [['entry', 'Entry', 'text'], ['amount', 'Amount entered', 'money']],
                $counts->map(fn ($k) => ['entry' => '#'.$k->attempt.' at '.$c->local($k->created_at, 'H:i'), 'amount' => (float) $k->amount])->all(), null, $counts->count().' '.($counts->count() === 1 ? 'entry' : 'entries').'. Result: '.$verdict.'.');
        }
        array_unshift($tables, self::table('Cash drawer', [['line', 'Line', 'text'], ['amount', 'Amount', 'money']], $drawer, null, $f['no_sales'] ? $f['no_sales'].' drawer opening(s) without a sale.' : null));
        if ($live->isNotEmpty()) {
            $tables[] = self::table('Orders still open', [['line', 'Line', 'text'], ['amount', 'Amount', 'money']], [['line' => $live->count().' open order(s) of this cashier', 'amount' => self::m($liveCents)]]);
        }

        return [
            'empty' => false,
            'kpis' => [self::kpi('Net revenue', $net, 'money', 'this shift', 'good'), self::kpi('Cash in the drawer', $expected, 'money', 'expected'), self::kpi('Open orders', $liveCents, 'money', $live->count().' still to settle', $liveCents > 0 ? 'warn' : null),
                self::kpi('Variance', $c->shift->variance === null ? '—' : (float) $c->shift->variance, $c->shift->variance === null ? 'text' : 'amount', $c->shift->variance === null ? 'known when the shift is closed' : 'counted minus expected', $c->shift->variance !== null && (float) $c->shift->variance < 0 ? 'bad' : null)],
            'charts' => [self::chart('drawer', 'bar', 'Where the drawer cash comes from', ['Opening', 'Cash sales', 'Put in', 'Refunds', 'Taken out'], [['name' => 'Cash', 'data' => [self::m($open), self::m($f['cash_sales']), self::m($f['deposits']), self::m(-$f['cash_refunds']), self::m(-$f['withdrawals'])]]]),
                ...($pays ? [self::chart('mix', 'doughnut', 'How guests paid', array_column(array_filter($pays, fn ($r) => $r['net'] > 0), 'name'), [['name' => 'Net', 'data' => array_map(fn ($r) => self::m($r['net']), array_values(array_filter($pays, fn ($r) => $r['net'] > 0)))]])] : [])],
            'tables' => $tables,
        ];
    }

    private function r_full_shift(ReportContext $c, array $o): array
    {
        $part = $this->r_revenue_by_type($c, []);
        $f = $this->cashFigures($c);
        $mvAll = $c->shift ? $f['movements'] : $this->movementsInWindow($c);
        $off = $this->writeOffLines($c);
        $voidRows = $c->voided->map(fn ($v) => ['at' => $c->local($v->closed_at, 'j M H:i'), 'order' => '#'.$v->id, 'where' => self::where($v), 'by' => $c->name($v->voided_by_staff_id), 'reason' => (string) $v->void_reason])->all();
        $refRows = $c->refunds->map(fn ($r) => ['at' => $c->local($r->created_at, 'j M H:i'), 'order' => '#'.$r->order_id, 'method' => (string) $r->method, 'amount' => self::m(TotalsService::cents($r->amount)), 'reason' => (string) $r->reason, 'by' => $c->name($r->staff_id)])->all();
        $mvRows = $mvAll->map(fn ($m) => ['at' => $c->local($m->created_at, 'j M H:i'), 'type' => $m->type_name ?: ucfirst(str_replace('_', ' ', $m->type)), 'amount' => self::m(TotalsService::cents($m->amount)), 'reason' => (string) $m->reason, 'by' => $c->name($m->staff_id)])->values()->all();
        $tables = $part['tables'];
        $tables[] = self::table('Refunds', [['at', 'When', 'text'], ['order', 'Order', 'text'], ['method', 'Paid back by', 'text'], ['amount', 'Amount', 'money'], ['reason', 'Reason', 'text'], ['by', 'By', 'text']], $refRows);
        $tables[] = self::table('Voided orders', [['at', 'When', 'text'], ['order', 'Order', 'text'], ['where', 'Where', 'text'], ['by', 'By', 'text'], ['reason', 'Reason', 'text']], $voidRows);
        $tables[] = self::table('Write-offs', [['at', 'When', 'text'], ['order', 'Order', 'text'], ['name', 'Item', 'text'], ['value', 'Value', 'money'], ['reason', 'Reason', 'text']],
            $off->map(fn ($r) => ['at' => $c->local($r['at'], 'j M H:i'), 'order' => '#'.$r['order_id'], 'name' => $r['name'], 'value' => self::m($r['value']), 'reason' => $r['reason']])->all());
        $tables[] = self::table('Cash in and out', [['at', 'When', 'text'], ['type', 'Type', 'text'], ['amount', 'Amount', 'money'], ['reason', 'Reason', 'text'], ['by', 'By', 'text']], $mvRows);

        return [
            'empty' => $part['empty'] && ! $voidRows && ! $mvRows,
            'kpis' => array_merge(array_slice($part['kpis'], 0, 2), [self::kpi('Voided orders', count($voidRows), 'int', null, $voidRows ? 'warn' : null), self::kpi('Written off', (int) $off->sum('value'), 'money', null, $off->isNotEmpty() ? 'warn' : null)]),
            'charts' => $part['charts'], 'tables' => $tables,
        ];
    }

    private function movementsInWindow(ReportContext $c): Collection
    {
        $z = (string) config('app.timezone');

        return CashMovement::where('created_at', '>=', $c->start->copy()->setTimezone($z))->where('created_at', '<', $c->end->copy()->setTimezone($z))->orderBy('id')->get();
    }

    private function r_account_registry(ReportContext $c, array $o): array
    {
        $refunded = $this->refundedByOrder($c);
        $rows = [];
        foreach ($c->sales as $s) {
            $ord = $s['order'];
            $pays = $c->orderPay[$ord->id] ?? collect();
            $rows[] = ['order' => '#'.$ord->id, 'at' => $c->local($ord->closed_at, 'j M H:i'), 'where' => self::where($ord), 'waiter' => $c->name($ord->waiter_id), 'guests' => (int) $ord->guest_count, 'subtotal' => self::m($s['subtotal']),
                'discount' => self::m($s['discount'] - $s['surcharge']), 'tax' => self::m($s['tax']), 'total' => self::m($s['total']), 'paid_with' => $pays->pluck('tender_label')->unique()->implode(', ') ?: ($s['total'] > 0 ? 'Closed unpaid' : '—'),
                'refunded' => self::m($refunded[$ord->id] ?? 0)];
        }
        $sum = fn ($k) => round(array_sum(array_column($rows, $k)), 2);

        return [
            'empty' => ! $rows,
            'kpis' => [self::kpi('Receipts', count($rows), 'int'), self::kpi('Total', (int) round($sum('total') * 100), 'money', 'tax included', 'good'), self::kpi('Tax', (int) round($sum('tax') * 100), 'money'), self::kpi('Refunded', (int) round($sum('refunded') * 100), 'money', null, $sum('refunded') > 0 ? 'warn' : null)],
            'charts' => [],
            'tables' => [self::table('Receipts', [['order', 'Order', 'text'], ['at', 'Closed', 'text'], ['where', 'Where', 'text'], ['waiter', 'Waiter', 'text'], ['guests', 'Guests', 'int'], ['subtotal', 'Items', 'money'], ['discount', 'Discount (−) / surcharge (+)', 'money'], ['tax', 'Tax', 'money'], ['total', 'Total', 'money'], ['paid_with', 'Paid with', 'text'], ['refunded', 'Refunded', 'money']], $rows,
                ['order' => 'Total', 'guests' => (int) array_sum(array_column($rows, 'guests')), 'subtotal' => $sum('subtotal'), 'discount' => $sum('discount'), 'tax' => $sum('tax'), 'total' => $sum('total'), 'refunded' => $sum('refunded')])],
            'notes' => ['Discount shows as a negative number and a surcharge as a positive one.'],
        ];
    }

    private function r_cash_roll(ReportContext $c, array $o): array
    {
        $z = (string) config('app.timezone');
        $q = FiscalReceipt::where('created_at', '>=', $c->start->copy()->setTimezone($z))->where('created_at', '<', $c->end->copy()->setTimezone($z));
        if ($c->shift) {
            $q->whereIn('order_id', $c->sales->pluck('order.id'));
        }
        $rows = $q->orderBy('id')->get();
        $by = $rows->groupBy('status')->map->count();

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Receipts', $rows->count(), 'int'), self::kpi('Sent', (int) ($by['submitted'] ?? 0), 'int', null, 'good'), self::kpi('Waiting or failed', $rows->count() - (int) ($by['submitted'] ?? 0), 'int', null, $rows->count() - (int) ($by['submitted'] ?? 0) > 0 ? 'warn' : null)],
            'charts' => $by->isEmpty() ? [] : [self::chart('status', 'doughnut', 'Receipt status', $by->keys()->map(fn ($k) => ucfirst((string) $k))->all(), [['name' => 'Receipts', 'data' => $by->values()->all()]], ['money' => false])],
            'tables' => [self::table('Fiscal receipts', [['at', 'Created', 'text'], ['order', 'Order', 'text'], ['kind', 'Type', 'text'], ['plugin', 'Fiscal service', 'text'], ['status', 'Status', 'text'], ['reference', 'Reference', 'text'], ['error', 'Last problem', 'text']],
                $rows->map(fn ($r) => ['at' => $c->local($r->created_at, 'j M H:i'), 'order' => '#'.$r->order_id, 'kind' => $r->kind === 'credit_note' ? 'Credit note' : 'Sale', 'plugin' => (string) $r->plugin_id, 'status' => ucfirst((string) $r->status), 'reference' => (string) $r->reference, 'error' => (string) $r->last_error])->all())],
        ];
    }

    // ------------------------------------------------------------------ staff

    private function r_staff_payments(ReportContext $c, array $o): array
    {
        $mv = $c->shift ? $this->cashFigures($c)['movements'] : $this->movementsInWindow($c);
        $mv = $mv->reject(fn ($m) => $m->type === 'no_sale')->values();
        $z = (string) config('app.timezone');
        $entries = HouseAccountEntry::where('created_at', '>=', $c->start->copy()->setTimezone($z))->where('created_at', '<', $c->end->copy()->setTimezone($z))
            ->when($c->shift, fn ($q) => $q->where('shift_id', $c->shift->id))->orderBy('id')->get();
        $accts = HouseAccount::whereIn('id', $entries->pluck('account_id'))->get()->keyBy('id');
        $staffEntries = $entries->filter(fn ($e) => ($accts[$e->account_id]->kind ?? null) === 'staff')->values();
        $in = TotalsService::cents($mv->where('type', 'deposit')->sum('amount'));
        $out = TotalsService::cents($mv->where('type', 'withdrawal')->sum('amount'));
        $charged = TotalsService::cents($staffEntries->where('type', 'charge')->sum('amount'));
        $repaid = TotalsService::cents($staffEntries->where('type', 'repayment')->sum('amount'));
        $byType = $mv->groupBy(fn ($m) => $m->type_name ?: ucfirst($m->type))->map(fn ($g) => TotalsService::cents($g->sum('amount')));

        return [
            'empty' => $mv->isEmpty() && $staffEntries->isEmpty(),
            'kpis' => [self::kpi('Cash put in', $in, 'money'), self::kpi('Cash taken out', $out, 'money', null, $out > 0 ? 'warn' : null), self::kpi('Charged to staff accounts', $charged, 'money'), self::kpi('Staff repayments', $repaid, 'money')],
            'charts' => $byType->isEmpty() ? [] : [self::chart('types', 'bar', 'Cash movements by type', $byType->keys()->all(), [['name' => 'Amount', 'data' => $byType->values()->map(fn ($v) => self::m($v))->all()]])],
            'tables' => [self::table('Cash deposits and withdrawals', [['at', 'When', 'text'], ['type', 'Type', 'text'], ['amount', 'Amount', 'money'], ['reference', 'Reference', 'text'], ['reason', 'Reason', 'text'], ['by', 'Entered by', 'text'], ['auth', 'Authorised by', 'text']],
                $mv->map(fn ($m) => ['at' => $c->local($m->created_at, 'j M H:i'), 'type' => $m->type_name ?: ucfirst($m->type), 'amount' => self::m(TotalsService::cents($m->amount)), 'reference' => (string) $m->reference, 'reason' => (string) $m->reason, 'by' => $c->name($m->staff_id), 'auth' => $m->authorized_by_id ? $c->name($m->authorized_by_id) : ''])->all()),
                self::table('Staff accounts', [['at', 'When', 'text'], ['account', 'Account', 'text'], ['type', 'Kind', 'text'], ['amount', 'Amount', 'money'], ['note', 'Note', 'text']],
                    $staffEntries->map(fn ($e) => ['at' => $c->local($e->created_at, 'j M H:i'), 'account' => $accts[$e->account_id]->name ?? '', 'type' => $e->type === 'charge' ? 'Bill charged' : 'Repayment', 'amount' => self::m(TotalsService::cents($e->amount)), 'note' => (string) $e->note])->all())],
        ];
    }

    private function r_staff_meals(ReportContext $c, array $o): array
    {
        $rows = $this->writeOffLines($c)->where('bearer_type', 'employee')->values();
        $by = $rows->groupBy(fn ($r) => $c->name($r['bearer_id']))->map(fn ($g, $n) => ['name' => (string) $n, 'lines' => $g->count(), 'qty' => self::qty((float) $g->sum('qty')), 'value' => self::m((int) $g->sum('value'))])->sortByDesc('value')->values();

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Meals value', (int) $rows->sum('value'), 'money', 'at menu price'), self::kpi('Lines', $rows->count(), 'int'), self::kpi('Employees', $by->count(), 'int')],
            'charts' => $by->isEmpty() ? [] : [self::chart('staff', 'hbar', 'Value by employee', $by->pluck('name')->all(), [['name' => 'Value', 'data' => $by->pluck('value')->all()]])],
            'tables' => [self::table('By employee', [['name', 'Employee', 'text'], ['lines', 'Lines', 'int'], ['qty', 'Quantity', 'qty'], ['value', 'Value', 'money']], $by->all(), ['name' => 'Total', 'lines' => $rows->count(), 'qty' => self::qty((float) $rows->sum('qty')), 'value' => self::m((int) $rows->sum('value'))]),
                self::table('Every line', [['at', 'When', 'text'], ['name', 'Item', 'text'], ['qty', 'Qty', 'qty'], ['value', 'Value', 'money'], ['bearer', 'Charged to', 'text'], ['reason', 'Reason', 'text'], ['comment', 'Comment', 'text']],
                    $rows->map(fn ($r) => ['at' => $c->local($r['at'], 'j M H:i'), 'name' => $r['name'], 'qty' => self::qty($r['qty']), 'value' => self::m($r['value']), 'bearer' => $r['bearer'], 'reason' => $r['reason'], 'comment' => $r['comment']])->all())],
            'notes' => ['These are write-offs where the cost was put on an employee. Bills an employee will pay for are under Payments to employees.'],
        ];
    }

    private function r_attendance(ReportContext $c, array $o): array
    {
        $z = (string) config('app.timezone');
        $rows = AttendanceSession::whereNotNull('clock_out_at')->where('clock_out_at', '>=', $c->start->copy()->setTimezone($z))->where('clock_out_at', '<', $c->end->copy()->setTimezone($z))->orderBy('clock_in_at')->get();
        $names = Staff::whereIn('id', $rows->pluck('staff_id'))->pluck('name', 'id');
        $hours = fn ($r) => round($r->clock_in_at->diffInMinutes($r->clock_out_at, true) / 60, 2);
        $by = $rows->groupBy('staff_id')->map(fn ($g, $id) => ['name' => $names[$id] ?? '#'.$id, 'hours' => round($g->sum($hours), 2), 'shifts' => $g->count()])->sortByDesc('hours')->values();

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Hours worked', round($rows->sum($hours), 2), 'text', 'closed attendances'), self::kpi('Attendances', $rows->count(), 'int'), self::kpi('People', $by->count(), 'int')],
            'charts' => $by->isEmpty() ? [] : [self::chart('hours', 'hbar', 'Hours by employee', $by->pluck('name')->all(), [['name' => 'Hours', 'data' => $by->pluck('hours')->all()]], ['money' => false])],
            'tables' => [self::table('Closed attendances', [['name', 'Employee', 'text'], ['in', 'Clocked in', 'text'], ['out', 'Clocked out', 'text'], ['hours', 'Hours', 'qty']],
                $rows->map(fn ($r) => ['name' => $names[$r->staff_id] ?? '#'.$r->staff_id, 'in' => $c->local($r->clock_in_at, 'j M H:i'), 'out' => $c->local($r->clock_out_at, 'j M H:i'), 'hours' => $hours($r)])->all(),
                ['name' => 'Total', 'hours' => round($rows->sum($hours), 2)])],
            'notes' => ['Only attendances that have been closed (clocked out) in the period are listed.'],
        ];
    }

    // ------------------------------------------------------------------ control

    private function r_discounts(ReportContext $c, array $o): array
    {
        $rows = [];
        foreach ($c->sales as $s) {
            foreach ($s['order']->discounts as $d) {
                $amt = $s['t']['row_amounts'][$d->id] ?? null;
                if ($amt === null) {
                    continue;
                }
                $rows[] = ['at' => $c->local($s['order']->closed_at, 'j M H:i'), 'order' => '#'.$s['order']->id, 'label' => (string) ($d->label ?: ucfirst((string) $d->type)), 'kind' => ($d->sign ?? -1) > 0 ? 'Surcharge' : 'Discount',
                    'on' => $d->order_item_id ? 'One item' : 'Whole order', 'by' => $c->name($d->applied_by_staff_id), 'cents' => (int) $amt];
            }
        }
        $disc = -array_sum(array_map(fn ($r) => min(0, $r['cents']), $rows));
        $sur = array_sum(array_map(fn ($r) => max(0, $r['cents']), $rows));
        $byLabel = collect($rows)->groupBy('label')->map(fn ($g, $l) => ['label' => (string) $l, 'times' => $g->count(), 'cents' => (int) $g->sum('cents')])->sortBy('cents')->values();
        $byStaff = collect($rows)->groupBy('by')->map(fn ($g, $n) => ['name' => (string) $n, 'cents' => -(int) $g->sum('cents')])->sortByDesc('cents')->values();
        $revenue = (int) $c->sales->sum('total');

        return [
            'empty' => ! $rows,
            'kpis' => [self::kpi('Discounts given', $disc, 'money', $revenue > 0 ? round($disc / ($revenue + $disc) * 100, 1).'% of sales before discounts' : null, $disc > 0 ? 'warn' : null), self::kpi('Surcharges added', $sur, 'money'), self::kpi('Times used', count($rows), 'int')],
            'charts' => $rows ? [self::chart('who', 'hbar', 'Discount value by person', $byStaff->pluck('name')->all(), [['name' => 'Given', 'data' => $byStaff->map(fn ($r) => self::m($r['cents']))->all()]]),
                self::chart('what', 'bar', 'By type of discount', $byLabel->pluck('label')->all(), [['name' => 'Effect on bills', 'data' => $byLabel->map(fn ($r) => self::m($r['cents']))->all()]])] : [],
            'tables' => [self::table('Every discount and surcharge', [['at', 'Closed', 'text'], ['order', 'Order', 'text'], ['label', 'What', 'text'], ['kind', 'Kind', 'text'], ['on', 'Applied to', 'text'], ['by', 'Applied by', 'text'], ['amount', 'Effect on the bill', 'money']],
                array_map(fn ($r) => ['at' => $r['at'], 'order' => $r['order'], 'label' => $r['label'], 'kind' => $r['kind'], 'on' => $r['on'], 'by' => $r['by'], 'amount' => self::m($r['cents'])], $rows),
                ['at' => 'Net effect', 'amount' => self::m(array_sum(array_column($rows, 'cents')))], 'A discount reduces the bill (negative); a surcharge adds to it (positive).')],
        ];
    }

    public const SENSITIVE = [
        'item_deleted_post_print' => 'Item deleted after sending', 'order_voided' => 'Order voided', 'guest_bill_voided' => 'Guest bill cancelled', 'order_closed_unpaid' => 'Order closed unpaid',
        'refund_issued' => 'Refund', 'cash_withdrawal' => 'Cash taken out', 'cash_no_sale' => 'Drawer opened without a sale', 'price_list_changed_off_schedule' => 'Price list changed off schedule',
        'tip_cancelled' => 'Tip cancelled', 'till_handover' => 'Till handed over', 'discount_removed' => 'Discount removed', 'weight_adjusted_post_cook' => 'Weight changed after cooking',
    ];

    private function r_sensitive(ReportContext $c, array $o): array
    {
        $z = (string) config('app.timezone');
        $q = AuditLog::whereIn('event_type', array_keys(self::SENSITIVE))->where('created_at', '>=', $c->start->copy()->setTimezone($z))->where('created_at', $c->shift ? '<=' : '<', $c->end->copy()->setTimezone($z));   // an open shift ends at this very second
        if ($c->shift) {
            $q->where('actor_staff_id', $c->shift->cashier_id);
        }
        $rows = $q->orderBy('id')->get();
        $names = Staff::whereIn('id', $rows->pluck('actor_staff_id')->merge($rows->pluck('authorizing_staff_id'))->filter()->unique())->pluck('name', 'id');
        $by = $rows->groupBy('event_type')->map->count()->sortDesc();
        $who = $rows->groupBy(fn ($r) => $names[$r->actor_staff_id] ?? '—')->map->count()->sortDesc();

        return [
            'empty' => $rows->isEmpty(),
            'kpis' => [self::kpi('Sensitive operations', $rows->count(), 'int', null, $rows->count() > 0 ? 'warn' : 'good'), self::kpi('Needed a manager', $rows->whereNotNull('authorizing_staff_id')->count(), 'int', 'confirmed with another person\'s PIN'), self::kpi('Most common', $by->isEmpty() ? '—' : self::SENSITIVE[$by->keys()->first()], 'text')],
            'charts' => $rows->isEmpty() ? [] : [self::chart('kinds', 'hbar', 'What happened', $by->keys()->map(fn ($k) => self::SENSITIVE[$k])->all(), [['name' => 'Times', 'data' => $by->values()->all()]], ['money' => false]),
                self::chart('who', 'doughnut', 'Who did it', $who->keys()->all(), [['name' => 'Times', 'data' => $who->values()->all()]], ['money' => false])],
            'tables' => [self::table('Every operation', [['at', 'When', 'text'], ['what', 'What', 'text'], ['order', 'Order', 'text'], ['by', 'By', 'text'], ['auth', 'Confirmed by', 'text'], ['reason', 'Reason', 'text']],
                $rows->map(fn ($r) => ['at' => $c->local($r->created_at, 'j M H:i'), 'what' => self::SENSITIVE[$r->event_type] ?? $r->event_type, 'order' => $r->order_id ? '#'.$r->order_id : '', 'by' => $names[$r->actor_staff_id] ?? '—', 'auth' => $names[$r->authorizing_staff_id] ?? '', 'reason' => (string) ($r->reason ?: ($r->payload['comment'] ?? ''))])->all())],
        ];
    }

    // ------------------------------------------------------------------ overview

    private function r_overview(ReportContext $c, array $o): array
    {
        $sales = $this->revenueSales($c);
        [$pays] = $this->paymentRows($c);
        $netRev = array_sum(array_column($pays, 'net'));
        $guests = (int) $sales->sum(fn ($s) => (int) $s['order']->guest_count);
        $lines = $this->soldLines($c);
        $groups = $this->groupBy($c, $lines, 'item', [])->sortByDesc('value')->values()->take(8);
        $off = (int) $this->writeOffLines($c)->sum('value');
        $disc = (int) $c->sales->sum('discount');
        $multi = $c->end->diffInHours($c->start, true) > 36;
        $trend = [];
        foreach ($sales as $s) {
            $k = $multi ? $c->dayKey($s['order']->closed_at) : (int) $c->local($s['order']->closed_at, 'G');
            $trend[$k] = ($trend[$k] ?? 0) + $s['total'] - $s['tax'];
        }
        if ($multi) {
            ksort($trend);
            $labels = array_map(fn ($d) => \Carbon\Carbon::parse($d)->format('D j M'), array_keys($trend));
            $vals = array_map(fn ($v) => self::m($v), array_values($trend));
        } else {
            $hs = array_values(array_filter($this->hourOrder($c), fn ($h) => isset($trend[$h])));
            $labels = array_map(fn ($h) => sprintf('%02d:00', $h), $hs);
            $vals = array_map(fn ($h) => self::m($trend[$h]), $hs);
        }
        $waiters = $sales->groupBy(fn ($s) => $c->name($s['order']->waiter_id))->map(fn ($g, $n) => ['name' => (string) $n, 'value' => (int) $g->sum(fn ($s) => $s['total'] - $s['tax'])])->sortByDesc('value')->values()->take(8);
        $pos = array_values(array_filter($pays, fn ($r) => $r['net'] > 0));

        return [
            'empty' => $c->sales->isEmpty() && $c->payments->isEmpty(),
            'kpis' => [self::kpi('Net revenue', $netRev, 'money', 'tax included, refunds off', 'good'), self::kpi('Orders', $sales->count(), 'int'), self::kpi('Average order', $sales->count() ? intdiv((int) $sales->sum('total'), $sales->count()) : 0, 'money'),
                self::kpi('Guests', $guests, 'int', $guests ? 'avg '.TotalsService::fmt(intdiv((int) $sales->sum('total'), $guests)).' each' : null), self::kpi('Discounts', $disc, 'money', null, $disc > 0 ? 'warn' : null), self::kpi('Written off', $off, 'money', null, $off > 0 ? 'warn' : null),
                self::kpi('Voided orders', $c->voided->count(), 'int', null, $c->voided->count() > 0 ? 'warn' : null), self::kpi('Refunded', TotalsService::cents($c->refunds->sum('amount')), 'money', null, $c->refunds->isNotEmpty() ? 'warn' : null)],
            'charts' => array_values(array_filter([
                $labels ? self::chart('trend', $multi ? 'line' : 'bar', $multi ? 'Net sales by day' : 'Net sales by hour', $labels, [['name' => 'Net sales', 'data' => $vals]]) : null,
                $pos ? self::chart('mix', 'doughnut', 'How guests paid', array_column($pos, 'name'), [['name' => 'Net', 'data' => array_map(fn ($r) => self::m($r['net']), $pos)]]) : null,
                $groups->isNotEmpty() ? self::chart('items', 'hbar', 'Top items', $groups->pluck('name')->all(), [['name' => 'Revenue', 'data' => $groups->map(fn ($r) => self::m($r['value']))->all()]]) : null,
                $waiters->isNotEmpty() ? self::chart('waiters', 'hbar', 'Net sales by waiter', $waiters->pluck('name')->all(), [['name' => 'Net sales', 'data' => $waiters->map(fn ($r) => self::m($r['value']))->all()]]) : null,
            ])),
            'tables' => [],
            'notes' => ['Open any report in the list for the detail behind these figures.'],
        ];
    }

    // ------------------------------------------------------------------ export

    /** Every table of a report as CSV, safe to open in a spreadsheet (cells starting with = + - @ are neutralised). */
    public function csv(array $report): string
    {
        $safe = fn ($v) => is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) ? "'".$v : $v;
        $f = fopen('php://temp', 'r+');
        fputcsv($f, [$report['title'], $report['scope']['label'], $report['generated_at']], ',', '"', '');
        foreach ($report['kpis'] as $k) {
            fputcsv($f, [$safe($k['label']), $safe($k['value'])], ',', '"', '');
        }
        foreach ($report['tables'] as $t) {
            fputcsv($f, [], ',', '"', '');
            fputcsv($f, [$safe($t['title'])], ',', '"', '');
            fputcsv($f, array_map(fn ($c) => $safe($c['label']), $t['columns']), ',', '"', '');
            foreach ($t['rows'] as $r) {
                fputcsv($f, array_map(fn ($c) => $safe($r[$c['key']] ?? ''), $t['columns']), ',', '"', '');
            }
            if ($t['totals']) {
                fputcsv($f, array_map(fn ($c) => $safe($t['totals'][$c['key']] ?? ''), $t['columns']), ',', '"', '');
            }
        }
        rewind($f);

        return stream_get_contents($f);
    }
}

<?php

namespace App\Services\Reports;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\Staff;
use App\Models\TillShift;
use App\Services\Orders\TotalsService;
use Carbon\CarbonInterface;

/** Takings by method and by cashier for a period, with refunds taken off. Built from the payment and refund ledgers only. */
class PaymentReport
{
    /** @return array<string, mixed> */
    public function build(CarbonInterface $from, CarbonInterface $to): array
    {
        $pay = Payment::where('status', Payment::SUCCEEDED)->whereBetween('completed_at', [$from, $to])->get();
        $refunds = Refund::where('status', 'succeeded')->whereBetween('created_at', [$from, $to])->get();
        $c = fn ($rows) => TotalsService::cents($rows->sum('amount'));

        $methods = [];
        foreach ($pay->groupBy('plugin_id') as $plugin => $rows) {
            $methods[$plugin] = ['plugin_id' => $plugin, 'label' => $rows->first()->tender_label, 'count' => $rows->count(), 'sales' => $c($rows), 'refunds' => 0, 'refund_count' => 0];
        }
        foreach ($refunds->groupBy('plugin_id') as $plugin => $rows) {
            $methods[$plugin] ??= ['plugin_id' => $plugin, 'label' => $plugin, 'count' => 0, 'sales' => 0, 'refunds' => 0, 'refund_count' => 0];
            $methods[$plugin]['refunds'] = $c($rows);
            $methods[$plugin]['refund_count'] = $rows->count();
        }

        $names = Staff::whereIn('id', $pay->pluck('staff_id')->merge($refunds->pluck('staff_id'))->filter()->unique())->pluck('name', 'id');
        $cashiers = [];
        foreach ($pay->groupBy('staff_id') as $id => $rows) {
            $cashiers[$id] = ['staff_id' => (int) $id, 'name' => $names[$id] ?? '—', 'count' => $rows->count(), 'sales' => $c($rows), 'refunds' => 0];
        }
        foreach ($refunds->groupBy('staff_id') as $id => $rows) {
            $cashiers[$id] ??= ['staff_id' => (int) $id, 'name' => $names[$id] ?? '—', 'count' => 0, 'sales' => 0, 'refunds' => 0];
            $cashiers[$id]['refunds'] = $c($rows);
        }

        $shifts = TillShift::where('status', 'closed')->whereBetween('closed_at', [$from, $to])->get();
        $out = fn (array $r) => array_merge($r, [
            'sales' => TotalsService::fmt($r['sales']), 'refunds' => TotalsService::fmt($r['refunds']), 'net' => TotalsService::fmt($r['sales'] - $r['refunds']),
        ]);

        return [
            'from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'currency' => (string) config('pos.currency', 'KES'),
            'sales' => TotalsService::fmt($c($pay)), 'refunds' => TotalsService::fmt($c($refunds)), 'net' => TotalsService::fmt($c($pay) - $c($refunds)),
            'payment_count' => $pay->count(), 'refund_count' => $refunds->count(),
            'failed_count' => Payment::where('status', Payment::FAILED)->whereBetween('completed_at', [$from, $to])->count(),
            'late_successes' => $pay->filter(fn ($p) => str_contains((string) $p->message, 'cancelled'))->count(),
            'manual_refunds' => $refunds->where('manual', true)->count(),
            'by_method' => array_values(array_map($out, $methods)),
            'by_cashier' => array_values(array_map($out, $cashiers)),
            'till_variance' => TotalsService::fmt(TotalsService::cents($shifts->sum('variance'))),
            'shifts_closed' => $shifts->count(),
        ];
    }
}

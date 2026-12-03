<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\TillShift;
use App\Services\Reports\PaymentReport;
use App\Services\Reports\ReportContext;
use App\Services\Reports\ReportEngine;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    /** GET api/reports/payments?from=YYYY-MM-DD&to=YYYY-MM-DD (default: today, whole days in the app's timezone) */
    public function payments(Request $request, PaymentReport $report): JsonResponse
    {
        $in = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        $from = Carbon::parse($in['from'] ?? 'today')->startOfDay();
        $to = Carbon::parse($in['to'] ?? ($in['from'] ?? 'today'))->endOfDay();
        if ($from->diffInDays($to) > 92) {
            return response()->json(['ok' => false, 'error' => 'Choose a period of three months or less.', 'code' => 'BAD_VALUE'], 422);
        }

        return response()->json(['ok' => true, 'report' => $report->build($from, $to)]);
    }

    /** GET api/reports/catalog: what can be opened, grouped, with the periods this store allows. */
    public function catalog(Request $request): JsonResponse
    {
        $staff = $request->user();
        $groups = [];
        foreach (ReportEngine::GROUPS as $k => $label) {
            $groups[] = ['key' => $k, 'label' => $label];
        }
        $reports = [];
        foreach (ReportEngine::available() as $key => $r) {
            $reports[] = ['key' => $key, 'group' => $r[0], 'title' => $r[1], 'blurb' => $r[2], 'codes' => ['shift' => $r[3][0], 'day' => $r[3][1]], 'options' => $r[4]];
        }
        $mine = TillShift::where('cashier_id', $staff->id)->where('status', 'open')->orderByDesc('id')->first();
        $can = ReportContext::canSelectPeriod();
        $recent = $can ? TillShift::orderByDesc('id')->limit(15)->get() : collect();
        $names = Staff::whereIn('id', $recent->pluck('cashier_id'))->pluck('name', 'id');
        $tz = ReportContext::timezone();

        return response()->json(['ok' => true, 'groups' => $groups, 'reports' => $reports, 'can_select_period' => $can, 'currency' => (string) config('pos.currency_symbol', ''), 'timezone' => $tz,
            'scopes' => $can ? ReportContext::SCOPES : ['shift' => ReportContext::SCOPES['shift']],
            'my_shift' => $mine ? ['id' => $mine->id, 'opened_at' => $mine->opened_at->copy()->setTimezone($tz)->format('D j M H:i')] : null,
            'shifts' => $recent->map(fn ($s) => ['id' => $s->id, 'label' => '#'.$s->id.' · '.($names[$s->cashier_id] ?? '—').' · '.$s->opened_at->copy()->setTimezone($tz)->format('j M H:i').($s->status === 'open' ? ' (open)' : '')])->values()]);
    }

    /** GET api/reports/run/{key}?scope=&from=&to=&shift_id=&by=&format=csv */
    public function run(Request $request, string $key, ReportEngine $engine)
    {
        $in = $request->validate(['scope' => ['nullable', 'string', 'max:12'], 'from' => ['nullable', 'string', 'max:10'], 'to' => ['nullable', 'string', 'max:10'], 'shift_id' => ['nullable', 'integer'],
            'by' => ['nullable', 'string', 'max:12'], 'format' => ['nullable', 'in:json,csv']]);
        $ctx = ReportContext::make($request->user(), $in);
        $report = $engine->build($key, $ctx, ['by' => $in['by'] ?? null]);
        if (($in['format'] ?? 'json') === 'csv') {
            return response($engine->csv($report), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.preg_replace('/[^a-z0-9]+/', '-', strtolower($report['title'])).'-'.now()->format('Ymd-Hi').'.csv"']);
        }

        return response()->json(['ok' => true, 'report' => $report]);
    }
}

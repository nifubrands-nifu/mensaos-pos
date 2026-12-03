<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Services\Kds\Board\InfoBoard;
use App\Services\Kds\Board\Live;
use App\Services\Kds\Board\Reports;
use App\Services\Kds\KdsCodes;
use App\Services\Kds\KdsSettings;
use App\Services\Kitchen\KitchenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the kitchen screen at /kds shows. Read-only and open to watch, like the rest of /api/station (a screen on the network is a paired device).
 * The visual reports need a code with KDS_REPORTS; a valid code opens them on that screen for a few minutes.
 */
class KdsDataController extends Controller
{
    private function open(): void
    {
        if (! config('pos.kitchen.open_station', true)) {
            throw new ApiException('The open kitchen screen is switched off.', 'STATION_CLOSED', 403);
        }
    }

    public function live(Request $r, KitchenService $kitchen, Live $live): JsonResponse
    {
        $this->open();

        return response()->json(['ok' => true, 'board' => ['ok' => true] + $kitchen->board(), 'panels' => $live->panels((int) $r->query('window', 30))]);
    }

    /** The storage control screen: one button per dish with its countdown. Open to watch. */
    public function shelf(\App\Services\Shelf\ShelfLife $sl): JsonResponse
    {
        $this->open();

        return response()->json($sl->board());
    }

    public function inventory(InfoBoard $info): JsonResponse
    {
        $this->open();

        return response()->json(['ok' => true] + $info->board());
    }

    /** Recent kitchen tickets with the stage and the three durations. */
    public function orders(): JsonResponse
    {
        $this->open();
        $jobs = DB::table('print_jobs')->where('kind', 'kitchen')->where('created_at', '>=', now()->subHours(24))->orderByDesc('id')->limit(80)->get();
        $orders = DB::table('orders')->leftJoin('restaurant_tables as t', 't.id', '=', 'orders.table_id')->whereIn('orders.id', $jobs->pluck('order_id'))->get(['orders.id', 'orders.tab_name', 't.label'])->keyBy('id');
        $who = DB::table('staff')->whereIn('id', $jobs->pluck('preparing_by')->merge($jobs->pluck('ready_by'))->filter()->unique())->pluck('name', 'id');

        return response()->json(['ok' => true, 'rows' => $jobs->map(fn ($j) => [
            'id' => $j->id, 'order_id' => $j->order_id, 'label' => ($orders[$j->order_id]->label ?? null) ? 'Table '.$orders[$j->order_id]->label : ($orders[$j->order_id]->tab_name ?? 'Order '.$j->order_id),
            'fired_at' => Carbon::parse($j->created_at)->toIso8601String(), 'stage' => $j->bumped_at ? 'ready' : ($j->preparing_at ? 'preparing' : 'new'),
            'wait_sec' => $j->wait_sec, 'prep_sec' => $j->prep_sec, 'total_sec' => $j->wait_sec !== null && $j->prep_sec !== null ? $j->wait_sec + $j->prep_sec : null, 'sopt_sec' => $j->sopt_sec,
            'class' => $j->class_strict, 'reason' => $j->reason_code, 'bulk' => (bool) $j->bulk_bump, 'took' => $who[$j->preparing_by] ?? null, 'ready_by' => $who[$j->ready_by] ?? null, 'load_level' => $j->load_level])->all()]);
    }

    public function settings(KdsCodes $codes): JsonResponse
    {
        $this->open();

        return response()->json(['ok' => true, 'settings' => KdsSettings::get(), 'kitchen_staff' => $codes->kitchenStaff(), 'shift' => app(\App\Services\Kds\Shifts::class)->summary(),
            'groups' => DB::table('kds_dish_groups')->orderBy('name')->get(['id', 'name', 'sdpt_sec'])->all(), 'storages' => DB::table('kds_storages')->where('is_active', true)->get(['id', 'name', 'kind', 'min_c', 'max_c'])->all()]);
    }

    /** A valid code with the reports right opens the reports on this screen for a few minutes. */
    public function unlock(Request $r, KdsCodes $codes): JsonResponse
    {
        $this->open();
        $staff = $codes->identify((string) $r->input('code', ''), null, $r->ip().'|'.(string) $r->header('X-Screen', ''));
        if (! $staff->hasPermission('KDS_REPORTS') && $codes->role($staff->id) !== 'head') {
            throw new ApiException('Reports are for the head chef and people with the reports right.', 'NOT_ALLOWED', 403);
        }
        $token = Str::random(40);
        Cache::put('kds-unlock:'.$token, ['by' => $staff->name], now()->addMinutes(10));

        return response()->json(['ok' => true, 'token' => $token, 'by' => $staff->name, 'minutes' => 10]);
    }

    public function reports(Request $r, Reports $reports): JsonResponse
    {
        $this->open();
        $u = Cache::get('kds-unlock:'.(string) $r->header('X-Unlock'));
        if (! $u) {
            throw new ApiException('Enter a code that has the reports right.', 'LOCKED', 403);
        }

        return response()->json(['ok' => true, 'by' => $u['by']] + $reports->build((int) $r->query('days', 14)));
    }

    /** The detailed kitchen reports (shift, production, wastage, batch, write-offs, prep times, prep by chef, efficiency), behind the same reports unlock. */
    public function kitchenReport(Request $r, \App\Services\Kds\Board\KitchenReports $kr): JsonResponse
    {
        $this->open();
        if (! Cache::get('kds-unlock:'.(string) $r->header('X-Unlock'))) {
            throw new ApiException('Enter a code that has the reports right.', 'LOCKED', 403);
        }

        return response()->json(['ok' => true] + $kr->run((string) $r->query('report', 'efficiency'), $r->query('from'), $r->query('to')));
    }
}

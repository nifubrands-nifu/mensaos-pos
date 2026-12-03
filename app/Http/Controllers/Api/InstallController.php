<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\LanGuard;
use App\Services\Hub\Install;
use App\Services\Sync\SyncService;
use Illuminate\Http\JsonResponse;
use App\Services\Sync\SyncState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** First-run setup of the primary POS: the cloud address and the one-time activation code from the Back Office. */
class InstallController extends Controller
{
    public function status(): JsonResponse
    {
        return response()->json(['ok' => true] + Install::status());
    }

    /** First-run setup by Back Office sign-in (Admin / Mentoruser@47 by default). Local to the till, and only while this till is not yet connected. */
    public function connect(Request $r, SyncService $sync): JsonResponse
    {
        if (! LanGuard::loopback(LanGuard::clientIp($r))) {
            throw new ApiException('Setup can only be done on the main till itself.', 'LOCAL_ONLY', 403);
        }
        $in = $r->validate(['site_code' => ['nullable', 'regex:/^[A-Za-z0-9_-]{1,30}$/'], 'cloud_url' => ['required', 'string', 'max:200'], 'username' => ['required', 'string', 'max:190'], 'password' => ['required', 'string', 'max:200'], 'terminal' => ['nullable', 'regex:/^[A-Za-z0-9_-]{1,40}$/']]);
        if (Install::state()) {
            throw new ApiException('This till is already connected. Use Tools to change it.', 'ALREADY_ACTIVATED', 409);
        }
        $status = Install::connect($in['cloud_url'], $in['username'], $in['password'], $in['terminal'] ?? (string) config('pos.sync.terminal'), $in['site_code'] ?? null);
        try {
            $first = $sync->run();
            $sync->pullStaff();   // users, floor and menu all come from the Back Office straight after setup
        } catch (\Throwable $e) {
            $first = ['pull' => ['ok' => false, 'message' => 'The first download did not finish; it will be retried.']];
        }

        return response()->json(['ok' => true, 'status' => $status, 'first_download' => $first]);
    }

    /**
     * Setup progress: what has arrived from the Back Office so far. The setup page polls this after connecting. Each call also nudges a download (at most every
     * 4 seconds), so the till fills up even where no scheduler is running yet. Counts only; this tells nothing to anyone on the network.
     */
    public function progress(SyncService $sync): JsonResponse
    {
        if (! Install::state()) {
            return response()->json(['ok' => true, 'activated' => false]);
        }
        if (Cache::add('install.progress.nudge', 1, 4)) {
            try {
                $sync->run(true, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $c = [
            'users' => \App\Models\Staff::where('is_active', true)->count(),
            'items' => \App\Models\Catalog\Item::count(),
            'tables' => \App\Models\RestaurantTable::count(),
            'places' => \App\Models\Catalog\ProductionPlace::count(),
            'devices' => \App\Models\Device::count(),
        ];
        $last = SyncState::get('last_result');

        return response()->json(['ok' => true, 'activated' => true, 'counts' => $c, 'ready' => $c['users'] > 0 && $c['items'] > 0 && $c['tables'] > 0,
            'message' => is_array($last) ? (string) ($last['pull'] ?? '') : null, 'nothing_published' => (bool) SyncState::get('nothing_published')]);
    }

    public function activate(Request $r, SyncService $sync): JsonResponse
    {
        // Setting up a till is done at the till itself, never from another machine.
        if (! LanGuard::loopback(LanGuard::clientIp($r))) {
            throw new ApiException('Setup can only be done on the main till itself.', 'LOCAL_ONLY', 403);
        }
        $in = $r->validate(['cloud_url' => ['nullable', 'string', 'max:200'], 'code' => ['required', 'string', 'max:1200'], 'terminal' => ['nullable', 'regex:/^[A-Za-z0-9_-]{1,40}$/'], 'replace' => ['nullable', 'boolean']]);
        if (Install::state() && ! ($in['replace'] ?? false)) {
            throw new ApiException('This till is already activated. Choose "replace" to activate it again.', 'ALREADY_ACTIVATED', 409);
        }
        if (Install::state() && ! ($r->user()?->hasPermission('DEVICE_MANAGE'))) {
            throw new ApiException('Sign in as a manager to activate this till again.', 'FORBIDDEN', 403);
        }
        $status = Install::activate($in['cloud_url'] ?? null, $in['code'], $in['terminal'] ?? (string) config('pos.sync.terminal'));
        // Fetch the menu, staff and prices straight away so the till is ready to trade; a failure here leaves it activated and retries every minute.
        try {
            $first = $sync->pull();
            $sync->pullStaff();   // the System Admin and the rest of the staff, straight away: the till makes no user of its own
        } catch (\Throwable $e) {
            $first = ['ok' => false, 'message' => 'The first download did not finish; it will be retried.', 'version' => null];
        }

        return response()->json(['ok' => true, 'status' => $status, 'first_download' => $first]);
    }

}

<?php

use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\OutOfStockController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\BarcodeController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\DiscountController;
use App\Http\Controllers\Api\GuestListController;
use App\Http\Controllers\Api\CreditController;
use App\Http\Controllers\Api\HouseAccountController;
use App\Http\Controllers\Api\FloorLayoutController;
use App\Http\Controllers\Api\HostController;
use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\DisplayController;
use App\Http\Controllers\Api\KitchenController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderListController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\RefundController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\TipController;
use App\Http\Controllers\Api\TillController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\PluginController;
use App\Http\Controllers\Api\OrderWorkflowController;
use App\Http\Controllers\Api\TabController;
use App\Http\Controllers\Api\TableController;
use App\Http\Controllers\Api\TakeoutController;
use App\Http\Controllers\Api\ToolsController;
use App\Http\Controllers\Api\DevicePushController;
use App\Http\Controllers\Api\HubController;
use App\Http\Controllers\Api\InstallController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Front end
|--------------------------------------------------------------------------
| The POS screens are static HTML/JS pages kept in resources/pages/ (not in public/), so they are
| only reachable at clean addresses: /menu, /till, /order-screen ... The PIN sign-in page is "/".
| Adding a page is just dropping name.html into resources/pages/. The old name.html addresses
| redirect (query string kept) so bookmarks and printed links keep working. The Vue SPA under
| /vue-app/ is still served straight from public/.
*/
$qs = fn (Illuminate\Http\Request $r) => $r->getQueryString() ? '?'.$r->getQueryString() : '';
foreach (glob(resource_path('pages/*.html')) ?: [] as $file) {
    $page = basename($file, '.html');
    // The page is a plain file, with the few venue settings the screens need written in (currency), so no screen has to guess them.
    $serve = fn () => response(str_replace('</head>', '<script>window.POS='.json_encode(['currency' => (string) config('pos.currency_symbol', '')], JSON_HEX_TAG | JSON_HEX_AMP).';</script><link rel="manifest" href="/manifest.webmanifest"><script src="/assets/js/splash.js"></script><script src="/assets/js/touch-keyboard.js" defer></script></head>', file_get_contents($file), $n), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    $path = $page === 'index' ? '/' : '/'.$page;
    $route = Route::get($path, $serve);
    in_array($page, \App\Http\Middleware\MenuScopeGuard::PAGES, true) && $route->middleware(\App\Http\Middleware\MenuScopeGuard::class);
    Route::get('/'.$page.'.html', fn (Illuminate\Http\Request $r) => redirect($path.$qs($r), 301));
    if ($page === 'index') {
        Route::get('/index', fn (Illuminate\Http\Request $r) => redirect('/'.$qs($r), 301));
    }
}

// Readers push here (ZKTeco ADMS uses fixed /iclock paths). Recognised by registered serial number; no session.
Route::match(['get', 'post'], 'iclock/{path}', [DevicePushController::class, 'iclock'])->where('path', '[A-Za-z]+');

/*
|--------------------------------------------------------------------------
| JSON API (session + CSRF protected, same paths the front end always used,
| minus the old ".php" suffix)
|--------------------------------------------------------------------------
*/
// Menu pictures, served from this POS's own storage so they show with no network. Named by content hash, so they never change.
Route::get('media/menu/{sha}', [\App\Http\Controllers\Api\ThemeController::class, 'picture'])->where('sha', '[a-f0-9]{40}')->middleware('throttle:600,1');

Route::prefix('api')->group(function () {
    // Primes the XSRF-TOKEN cookie so static pages can send X-XSRF-TOKEN (see public/assets/js/csrf.js).
    Route::get('csrf', fn () => response()->json(['ok' => true]));

    // Payment providers call back here (any HTTP verb, since providers differ). Each URL carries a per-plugin secret.
    Route::match(['get', 'post'], 'webhooks/payments/{plugin}/{token}', PaymentWebhookController::class)->where('plugin', '[a-z0-9-]+');

    // The kitchen and dispatch screens need no sign-in to watch; every change is made with the person's own code (StationController).
    Route::prefix('station')->middleware('throttle:240,1')->group(function () {
        $c = \App\Http\Controllers\Api\StationController::class;
        Route::get('board', [$c, 'board']);
        Route::get('status', [$c, 'status']);
        Route::get('recipe/{item}', [$c, 'recipe'])->whereNumber('item');
        $do = fn (string $path, string $kind, string $method) => Route::post($path, fn (Illuminate\Http\Request $r, ...$a) => app($c)->act($r, $kind, $method, ...array_map('intval', array_values($a))))->whereNumber(['line', 'job', 'order']);
        // KDS (guide): load, two-stage bump, batches, standards. Open to watch; changes carry a personal code and a named right.
        $k = \App\Http\Controllers\Api\KdsController::class;
        $d = \App\Http\Controllers\Api\KdsDataController::class;                  // what the /kds screen shows (read-only)
        Route::get('kds/data/live', [$d, 'live']);
        Route::get('kds/data/shelf', [$d, 'shelf']);
        Route::get('kds/data/inventory', [$d, 'inventory']);
        Route::get('kds/data/orders', [$d, 'orders']);
        Route::get('kds/data/settings', [$d, 'settings']);
        Route::post('kds/data/unlock', [$d, 'unlock'])->middleware('throttle:20,1');
        Route::get('kds/data/reports', [$d, 'reports']);
        Route::get('kds/data/kitchen-report', [$d, 'kitchenReport']);
        Route::get('kds/state', [$k, 'state']);
        Route::post('kds/verify', [$k, 'verify']);
        Route::post('kds/tickets/{job}/prepare', [$k, 'prepare'])->whereNumber('job');
        Route::post('kds/tickets/{job}/ready', [$k, 'ready'])->whereNumber('job');
        Route::post('kds/shelf/cook', [$k, 'shelfCook'])->middleware('throttle:60,1');
        Route::post('kds/shelf/writeoff', [$k, 'shelfWriteoff'])->middleware('throttle:60,1');
        Route::post('kds/shelf/edit', [$k, 'shelfEdit'])->middleware('throttle:60,1');
        Route::post('kds/shelf/report', [$k, 'shelfReport'])->middleware('throttle:30,1');
        Route::post('kds/batches', [$k, 'produceBatch']);
        Route::post('kds/batches/{batch}/take', [$k, 'takeBatch'])->whereNumber('batch');
        Route::post('kds/storages/{storage}/temperature', [$k, 'temperature'])->whereNumber('storage');
        Route::post('kds/settings', [$k, 'settings']);
        Route::post('kds/standards', [$k, 'standard']);
        Route::post('kds/groups', [$k, 'group']);
        Route::post('kds/prep-items', [$k, 'prepItem']);
        Route::post('kds/codes/own', [$k, 'setOwnCode']);
        Route::post('kds/codes/assign', [$k, 'assignCode'])->middleware('throttle:30,1');
        Route::post('kds/codes/{staff}/role', [$k, 'setRole'])->whereNumber('staff');
        Route::post('kds/shift/start', [$k, 'shiftStart']);
        Route::post('kds/shift/end', [$k, 'shiftEnd']);
        Route::post('kds/codes/{staff}/reset', [$k, 'resetCode'])->whereNumber('staff');
        $do('items/{line}/status', 'cook', 'status');
        $do('items/{line}/weight', 'cook', 'weight');
        $do('tickets/{job}/bump', 'cook', 'bump');
        $do('items/bump', 'cook', 'bumpItems');
        $do('orders/{order}/bump', 'cook', 'bumpOrder');
        $do('orders/{order}/fire-course', 'cook', 'fireCourse');
        $do('tickets/{job}/recall', 'cook', 'recall');
        $do('cancels/{job}/ack', 'cook', 'acknowledge');
        $do('tickets/{job}/serve', 'dispatch', 'serveTicket');
        $do('items/serve', 'dispatch', 'serveItems');
        $do('orders/{order}/serve', 'dispatch', 'serveOrder');
        $do('orders/{order}/step', 'dispatch', 'step');
    });

    Route::post('devices/heartbeat', [DevicePushController::class, 'heartbeat'])->middleware('throttle:60,1');

    // The sign-in screen's feed: public (nobody is signed in yet), read only, no personal data.
    // The look and feel from the back office: public (the sign-in screen is themed too), read only, no personal data.
    Route::get('theme', [\App\Http\Controllers\Api\ThemeController::class, 'show'])->middleware('throttle:120,1');

    // Setup and the restaurant hub. Status and pairing are open to the network by design (a phone has no token before it pairs); everything else is guarded.
    Route::get('install/status', [InstallController::class, 'status']);
    Route::get('install/progress', [InstallController::class, 'progress'])->middleware('throttle:60,1');
    Route::post('install/connect', [InstallController::class, 'connect'])->middleware('throttle:10,1');
    Route::post('install/activate', [InstallController::class, 'activate'])->middleware('throttle:10,1');
    Route::post('hub/pair', [HubController::class, 'pair'])->middleware('throttle:10,1');
    Route::get('hub/ping', [HubController::class, 'ping'])->middleware('throttle:120,1');
    Route::get('hub/replica/manifest', [HubController::class, 'replicaManifest'])->middleware('throttle:30,1');
    Route::get('hub/replica/snapshot', [HubController::class, 'replicaSnapshot'])->middleware('throttle:10,1');
    Route::get('hub/replica/pki', [HubController::class, 'replicaPki'])->middleware('throttle:10,1');
    Route::post('hub/replica/register', [HubController::class, 'replicaRegister'])->middleware('throttle:10,1');

    Route::get('login-image', function () {
        $h = \App\Services\Sync\SyncConfig::loginImage() ?? abort(404);

        return response($h['bytes'], 200, ['Content-Type' => $h['mime'], 'Cache-Control' => 'public, max-age=300', 'ETag' => '"'.$h['sha1'].'"', 'X-Content-Type-Options' => 'nosniff']);
    })->middleware('throttle:60,1');
    Route::get('notices/login', [NoticeController::class, 'login'])->middleware('throttle:60,1');

    Route::post('auth/login', [AuthController::class, 'login']);
    Route::post('auth/login-password', [AuthController::class, 'loginPassword'])->middleware('throttle:20,1');
    Route::post('auth/logout', [AuthController::class, 'logout']);

    // Any open page nudges the sync once a minute, so the till syncs even where the scheduler is not running.
    Route::post('sync/tick', \App\Http\Controllers\Api\SyncTickController::class)->middleware('throttle:120,1');

    // attendance: identified by PIN, no POS session needed. Separate from the dashboard.
    Route::prefix('attendance')->group(function () {
        Route::post('status', [AttendanceController::class, 'status']);
        Route::post('clock-in', [AttendanceController::class, 'clockIn']);
        Route::post('clock-out', [AttendanceController::class, 'clockOut']);
        Route::get('board', [AttendanceController::class, 'board']);
        Route::post('break-start', [AttendanceController::class, 'breakStart']);
        Route::post('break-end', [AttendanceController::class, 'breakEnd']);
        Route::post('week', [AttendanceController::class, 'week']);
        // Control and change attendance: PIN on every call, rights checked per action (ATTENDANCE_*).
        Route::prefix('control')->middleware('throttle:60,1')->group(function () {
            $c = \App\Http\Controllers\Api\AttendanceControlController::class;
            foreach (['day', 'accept', 'force', 'add', 'edit', 'delete', 'report'] as $a) {
                Route::post($a, [$c, $a]);
            }
        });
    });

    // Everything below needs a POS session AND an active attendance session.
    // The signed-in part of the API lives in routes/pos_authenticated.php (shared with API v1).
    Route::middleware(['auth', 'attendance.active'])->group(require base_path('routes/pos_authenticated.php'));
});

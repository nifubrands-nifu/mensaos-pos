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
use App\Http\Controllers\Api\OrderDocumentController;
use App\Http\Controllers\Api\PrintTemplateController;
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
use App\Http\Controllers\Api\TableAssignmentController;
use App\Http\Controllers\Api\TicketSalesController;
use App\Http\Controllers\Api\TableController;
use App\Http\Controllers\Api\TakeoutController;
use App\Http\Controllers\Api\ToolsController;
use App\Http\Controllers\Api\DevicePushController;
use App\Http\Controllers\Api\HubController;
use App\Http\Controllers\Api\InstallController;
use Illuminate\Support\Facades\Route;

/*
| Everything that needs a signed-in employee with an active attendance session.
| Registered twice (routes/web.php under /api with the cookie session, routes/api.php under /api/v1 with a bearer token),
| so the phone apps use exactly the same endpoints and rules as the till.
*/
return function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::get('permissions/me', [AuthController::class, 'permissions']);
        Route::get('dashboard/actions', [DashboardController::class, 'actions']);
        Route::get('audit/events', [AuditController::class, 'events'])->middleware('permission:AUDIT_VIEW');

        // Catalog (read-only) and the out-of-stock list.
        Route::get('catalog/menu', [CatalogController::class, 'menu']);
        Route::get('catalog/categories', [CatalogController::class, 'categories']);
        Route::get('catalog/quick-menus', [CatalogController::class, 'quickMenus']);
        Route::get('catalog/items/{item}', [CatalogController::class, 'item'])->whereNumber('item');
        Route::get('out-of-stock', [OutOfStockController::class, 'index']);
        Route::delete('out-of-stock', [OutOfStockController::class, 'clear']);
        Route::put('out-of-stock/{item}', [OutOfStockController::class, 'put'])->whereNumber('item');
        Route::delete('out-of-stock/{item}', [OutOfStockController::class, 'destroy'])->whereNumber('item');

        // Orders section — each view mode is gated by the role -> views map.
        Route::get('tables/floorplan', [TableController::class, 'floorplan'])->middleware('view.access:floor_plan');
        Route::get('tables/all_tables', [TableController::class, 'allTables'])->middleware('view.access:all_tables');
        Route::get('tables/by_waiter', [TableController::class, 'byWaiter'])->middleware('view.access:by_waiter');

        Route::get('tabs/list', [TabController::class, 'index'])->middleware('view.access:tabs');
        Route::post('tabs/create', [TabController::class, 'store'])->middleware(['view.access:tabs', 'permission:F_CHO', 'idempotent']);

        // Take-out shares the "tabs" view bucket.
        Route::get('takeout/list', [TakeoutController::class, 'index'])->middleware('view.access:tabs');
        Route::post('takeout/create', [TakeoutController::class, 'store'])->middleware(['view.access:tabs', 'idempotent']);

        Route::get('deletion-reasons', [OrderWorkflowController::class, 'reasons']);
        Route::get('discount-options', [DiscountController::class, 'options']);

        // Plugins (Phase 8): management is for PLUGIN_MANAGE holders.
        Route::middleware('permission:PLUGIN_MANAGE')->prefix('plugins')->group(function () {
            Route::get('/', [PluginController::class, 'index']);
            Route::middleware('idempotent')->group(function () {
                Route::post('{plugin}/install', [PluginController::class, 'install']);
                Route::post('{plugin}/configure', [PluginController::class, 'configure']);
                Route::post('{plugin}/enable', [PluginController::class, 'enable']);
                Route::post('{plugin}/test', [PluginController::class, 'test']);
                Route::post('{plugin}/actions/{action}', [PluginController::class, 'action']);
            });
        });
        // Tools (Phase 10): devices, assignments, print and fiscal queues, reader enrolments. DEVICE_MANAGE only.
        Route::middleware('permission:DEVICE_MANAGE')->prefix('hub')->group(function () {
            Route::get('devices', [HubController::class, 'devices']);
            Route::post('pair-code', [HubController::class, 'code'])->middleware('throttle:30,1');
            Route::delete('devices/{id}', [HubController::class, 'revoke'])->whereNumber('id');
        });

        // Print templates: edit with a preview before saving (TEMPLATE_MANAGE).
        Route::middleware('permission:TEMPLATE_MANAGE')->prefix('print-templates')->group(function () {
            Route::get('/', [PrintTemplateController::class, 'index']);
            Route::post('{kind}/preview', [PrintTemplateController::class, 'preview'])->where('kind', '[a-z_]+')->middleware('throttle:60,1');
            Route::put('{kind}', [PrintTemplateController::class, 'save'])->where('kind', '[a-z_]+')->middleware('idempotent');
            Route::delete('{kind}', [PrintTemplateController::class, 'reset'])->where('kind', '[a-z_]+')->middleware('idempotent');
        });
        // Documents for one order: print a receipt / tax receipt / delivery ticket, or e-mail the receipt.
        Route::post('orders/{order}/print/{kind}', [OrderDocumentController::class, 'print'])->whereNumber('order')->where('kind', '[a-z_]+')->middleware('idempotent');
        Route::get('print-preview-settings', [OrderDocumentController::class, 'previewSettings']);
        Route::get('orders/{order}/documents', [OrderDocumentController::class, 'documents'])->whereNumber('order');
        Route::get('orders/{order}/preview/{kind}', [OrderDocumentController::class, 'preview'])->whereNumber('order')->where('kind', '[a-z_]+');
        Route::get('print-jobs/{job}/view', [OrderDocumentController::class, 'view'])->whereNumber('job');
        Route::post('orders/{order}/email-receipt', [OrderDocumentController::class, 'email'])->whereNumber('order')->middleware(['idempotent', 'throttle:20,1']);

        Route::middleware('permission:DEVICE_MANAGE')->prefix('tools')->group(function () {
            Route::get('/', [ToolsController::class, 'overview']);
            Route::get('sync', [ToolsController::class, 'syncStatus']);
            Route::post('sync/force', [ToolsController::class, 'syncForce'])->middleware('throttle:10,1');
            Route::post('sync/test', [ToolsController::class, 'syncTest'])->middleware('throttle:10,1');
            Route::get('staff-ids', [ToolsController::class, 'staffIds']);
            Route::get('printers', [ToolsController::class, 'printers']);
            Route::get('hardware', [ToolsController::class, 'hardware']);
            Route::post('hardware/check', [ToolsController::class, 'hardwareCheck'])->middleware('throttle:10,1');
            Route::middleware('idempotent')->group(function () {
                Route::post('devices', [ToolsController::class, 'save']);
                Route::put('devices/{device}', [ToolsController::class, 'save'])->whereNumber('device');
                Route::delete('devices/{device}', [ToolsController::class, 'destroy'])->whereNumber('device');
                Route::post('devices/{device}/test', [ToolsController::class, 'test'])->whereNumber('device');
                Route::post('devices/{device}/identify', [ToolsController::class, 'identify'])->whereNumber('device');
                Route::post('discover', [ToolsController::class, 'discover']);
                Route::put('roles/{role}', [ToolsController::class, 'assign'])->where('role', '[a-z_]+');
                Route::put('printer-routes', [ToolsController::class, 'saveRouting']);
                Route::post('drawer/open', [ToolsController::class, 'openDrawer']);
                Route::post('print-jobs/{job}/retry', [ToolsController::class, 'retryPrint'])->whereNumber('job');
                Route::post('fiscal/{receipt}/retry', [ToolsController::class, 'retryFiscal'])->whereNumber('receipt');
                Route::put('staff-ids/{staff}', [ToolsController::class, 'setStaffId'])->whereNumber('staff');
            });
        });
        Route::get('payments/{payment}', [PaymentController::class, 'show'])->whereNumber('payment');
        Route::post('payments/{payment}/code', [PaymentController::class, 'code'])->whereNumber('payment')->middleware('idempotent');
        Route::post('payments/{payment}/cancel', [PaymentController::class, 'cancel'])->whereNumber('payment')->middleware('idempotent');
        // Service modules (Phase 9b).
        Route::middleware('permission:RESERVATION_MANAGE')->prefix('reservations')->group(function () {
            Route::get('/', [ReservationController::class, 'index']);
            Route::get('floor', [ReservationController::class, 'floor']);
            Route::get('{reservation}', [ReservationController::class, 'show'])->whereNumber('reservation');
            Route::middleware('idempotent')->group(function () {
                Route::post('{reservation}/deposits', [ReservationController::class, 'deposit'])->whereNumber('reservation');
                Route::post('{reservation}/deposits/refund', [ReservationController::class, 'refundDeposit'])->whereNumber('reservation');
                Route::put('{reservation}/items', [ReservationController::class, 'items'])->whereNumber('reservation');
                Route::post('/', [ReservationController::class, 'store']);
                Route::put('{reservation}', [ReservationController::class, 'update'])->whereNumber('reservation');
                Route::post('{reservation}/cancel', [ReservationController::class, 'cancel'])->whereNumber('reservation');
                Route::post('{reservation}/seat', [ReservationController::class, 'seat'])->whereNumber('reservation');
                Route::post('{reservation}/restore', [ReservationController::class, 'restore'])->whereNumber('reservation');
                Route::post('{reservation}/start', [ReservationController::class, 'banquetStart'])->whereNumber('reservation');
            });
        });
        Route::middleware('permission:RESERVATION_MANAGE')->prefix('host')->group(function () {
            Route::get('board', [HostController::class, 'board']);
            Route::middleware('idempotent')->group(function () {
                Route::post('reservations', [HostController::class, 'book']);
                Route::post('reservations/{reservation}/arrive', [HostController::class, 'arrive'])->whereNumber('reservation');
                Route::post('reservations/{reservation}/seat', [HostController::class, 'seat'])->whereNumber('reservation');
                Route::post('reservations/{reservation}/no-show', [HostController::class, 'noShow'])->whereNumber('reservation');
                Route::post('orders/{order}/move', [HostController::class, 'move'])->whereNumber('order');
                Route::post('waitlist', [HostController::class, 'walkIn']);
                Route::post('waitlist/{entry}/seat', [HostController::class, 'seatWalkIn'])->whereNumber('entry');
                Route::post('waitlist/{entry}/drop', [HostController::class, 'dropWalkIn'])->whereNumber('entry');
            });
        });

        Route::get('redeem/check', [PaymentController::class, 'redeemCheck'])->middleware('permission:PAYMENT_TAKE');

        Route::middleware('permission:PAYMENT_TAKE')->prefix('tickets')->group(function () {
            Route::get('events', [TicketSalesController::class, 'events']);
            Route::post('sell', [TicketSalesController::class, 'sell'])->middleware('idempotent');
            Route::get('voucher/{code}', [TicketSalesController::class, 'voucher']);
            Route::post('voucher/redeem', [TicketSalesController::class, 'redeem'])->middleware('idempotent');
        });

        Route::middleware('permission:TABLE_ASSIGN')->prefix('table-assignments')->group(function () {
            Route::get('/', [TableAssignmentController::class, 'show']);
            Route::put('{staff}', [TableAssignmentController::class, 'update'])->whereNumber('staff')->middleware('idempotent');
        });

        Route::middleware('permission:FLOOR_LAYOUT')->prefix('floor')->group(function () {
            Route::get('layout', [FloorLayoutController::class, 'show']);
            Route::middleware('idempotent')->group(function () {
                Route::put('layout/tables', [FloorLayoutController::class, 'update']);
                Route::post('layout/tables', [FloorLayoutController::class, 'addTable']);
                Route::delete('layout/tables/{table}', [FloorLayoutController::class, 'deleteTable'])->whereNumber('table');
                Route::post('layout/sections', [FloorLayoutController::class, 'addSection']);
                Route::post('layout/setups', [FloorLayoutController::class, 'saveSetup']);
                Route::post('layout/setups/{layout}/apply', [FloorLayoutController::class, 'applySetup'])->whereNumber('layout');
                Route::delete('layout/setups/{layout}', [FloorLayoutController::class, 'deleteSetup'])->whereNumber('layout');
            });
        });

        Route::middleware('permission:RESERVATION_MANAGE')->prefix('banquet-menus')->group(function () {
            Route::get('/', [ReservationController::class, 'menus']);
            Route::middleware('idempotent')->group(function () {
                Route::post('/', [ReservationController::class, 'saveMenu']);
                Route::put('{menu}', [ReservationController::class, 'saveMenu'])->whereNumber('menu');
                Route::delete('{menu}', [ReservationController::class, 'deleteMenu'])->whereNumber('menu');
            });
        });
        // Company credit accounts: asking needs RESERVATION_MANAGE; approving, charging and receiving payments check their own permission inside.
        Route::middleware('permission:RESERVATION_MANAGE')->prefix('credit')->group(function () {
            Route::get('accounts', [CreditController::class, 'index']);
            Route::get('accounts/{account}', [CreditController::class, 'statement'])->whereNumber('account');
            Route::middleware('idempotent')->group(function () {
                Route::post('accounts', [CreditController::class, 'request']);
                Route::post('accounts/{account}/approve', [CreditController::class, 'approve'])->whereNumber('account');
                Route::post('accounts/{account}/suspend', [CreditController::class, 'suspend'])->whereNumber('account');
                Route::post('accounts/{account}/payments', [CreditController::class, 'receive'])->whereNumber('account');
            });
        });
        Route::get('orders/{order}/settle-options', [CreditController::class, 'options'])->whereNumber('order');
        Route::post('orders/{order}/payments/deposit', [CreditController::class, 'applyDeposit'])->whereNumber('order')->middleware(['permission:PAYMENT_TAKE', 'idempotent']);
        Route::post('orders/{order}/payments/credit', [CreditController::class, 'charge'])->whereNumber('order')->middleware(['permission:PAYMENT_TAKE', 'idempotent']);
        Route::middleware('permission:DELIVERY_MANAGE')->prefix('delivery')->group(function () {
            Route::get('/', [DeliveryController::class, 'index']);
            Route::get('options', [DeliveryController::class, 'options']);
            Route::get('workload', [DeliveryController::class, 'workload']);
            Route::get('drivers', [DeliveryController::class, 'drivers']);
            Route::get('customers', [DeliveryController::class, 'customers']);
            Route::get('zone', [DeliveryController::class, 'zone']);
            Route::get('{order}', [DeliveryController::class, 'show'])->whereNumber('order');
            Route::post('/', [DeliveryController::class, 'store'])->middleware('idempotent');
            Route::post('customers/{customer}/risk', [DeliveryController::class, 'risk'])->whereNumber('customer')->middleware('idempotent');
            Route::post('{order}/status', [DeliveryController::class, 'status'])->whereNumber('order')->middleware('idempotent');
            Route::post('{order}/{command}', [DeliveryController::class, 'command'])->whereNumber('order')->where('command', 'prepare|reprice|reschedule|pack|unpack|assign|dispatch|handover|delivered|return|close|reopen|cancel|problem|mode')->middleware('idempotent');
        });
        Route::get('guests', [GuestListController::class, 'guests']);
        Route::get('companies', [GuestListController::class, 'companies']);
        Route::middleware(['permission:GUEST_MANAGE', 'idempotent'])->group(function () {
            Route::post('guests', [GuestListController::class, 'saveGuest']);
            Route::put('guests/{customer}', [GuestListController::class, 'saveGuest'])->whereNumber('customer');
            Route::post('companies', [GuestListController::class, 'saveCompany']);
            Route::put('companies/{company}', [GuestListController::class, 'saveCompany'])->whereNumber('company');
        });
        Route::get('me/personal', [TeamController::class, 'personal']);
        Route::get('messages', [TeamController::class, 'messages']);
        Route::post('messages', [TeamController::class, 'send'])->middleware('idempotent');
        Route::post('messages/{message}/read', [TeamController::class, 'read'])->whereNumber('message');
        Route::post('scanner/seen', [ToolsController::class, 'scannerSeen'])->middleware('throttle:60,1');
        Route::get('catalog/barcode/{code}', [BarcodeController::class, 'lookup'])->where('code', '[A-Za-z0-9\-. ]+');
        Route::middleware('permission:BARCODE_MANAGE')->prefix('barcodes')->group(function () {
            Route::get('/', [BarcodeController::class, 'index']);
            Route::middleware('idempotent')->group(function () {
                Route::put('items/{item}', [BarcodeController::class, 'set'])->whereNumber('item');
                Route::post('print', [BarcodeController::class, 'print']);
                Route::post('jobs/{job}/confirm', [BarcodeController::class, 'confirm'])->whereNumber('job');
            });
        });

        // Kitchen display (Phase 9) and the customer display feed.
        Route::middleware('permission:KITCHEN_VIEW')->prefix('kitchen')->group(function () {
            Route::get('board', [KitchenController::class, 'board']);
            Route::get('recipe/{item}', [KitchenController::class, 'recipe'])->whereNumber('item');
            Route::middleware('idempotent')->group(function () {
                Route::post('items/{line}/status', [KitchenController::class, 'status'])->whereNumber('line');
                Route::post('items/{line}/weight', [KitchenController::class, 'weight'])->whereNumber('line');
                Route::post('tickets/{job}/bump', [KitchenController::class, 'bump'])->whereNumber('job');
                Route::post('items/bump', [KitchenController::class, 'bumpItems']);
                Route::post('orders/{order}/bump', [KitchenController::class, 'bumpOrder'])->whereNumber('order');
                Route::post('tickets/{job}/serve', [KitchenController::class, 'serveTicket'])->whereNumber('job');
                Route::post('items/serve', [KitchenController::class, 'serveItems']);
                Route::post('orders/{order}/serve', [KitchenController::class, 'serveOrder'])->whereNumber('order');
                Route::post('orders/{order}/step', [KitchenController::class, 'step'])->whereNumber('order');
                Route::post('orders/{order}/fire-course', [KitchenController::class, 'fireCourse'])->whereNumber('order');
                Route::post('tickets/{job}/recall', [KitchenController::class, 'recall'])->whereNumber('job');
                Route::post('cancels/{job}/ack', [KitchenController::class, 'acknowledge'])->whereNumber('job');
            });
        });
        Route::get('display/current', [DisplayController::class, 'current']);
        Route::get('display/board', [DisplayController::class, 'board']);

        // Till, refunds and the payments report (Phase 8b). The services check permissions themselves so a PIN can confirm.
        Route::get('till', [TillController::class, 'show']);
        Route::post('till/open', [TillController::class, 'open'])->middleware('idempotent');
        Route::get('till/close-check', [TillController::class, 'closeCheck']);
        Route::post('till/resolve-orders', [TillController::class, 'resolveOrders'])->middleware('idempotent');
        Route::post('till/close', [TillController::class, 'close'])->middleware('idempotent');
        Route::post('till/handover', [TillController::class, 'handover'])->middleware('idempotent');
        Route::post('till/{type}', [TillController::class, 'movement'])->whereIn('type', ['deposit', 'withdrawal', 'no_sale'])->middleware('idempotent');
        // House accounts: staff to pay, complimentary, other.
        Route::get('house-accounts', [HouseAccountController::class, 'index']);
        Route::post('house-accounts', [HouseAccountController::class, 'store'])->middleware('idempotent');
        Route::post('house-accounts/staff', [HouseAccountController::class, 'staffAccounts'])->middleware('idempotent');
        Route::put('house-accounts/{account}', [HouseAccountController::class, 'update'])->whereNumber('account');
        Route::get('house-accounts/{account}', [HouseAccountController::class, 'statement'])->whereNumber('account');
        Route::post('house-accounts/{account}/repayments', [HouseAccountController::class, 'repay'])->whereNumber('account')->middleware('idempotent');
        Route::post('orders/{order}/payments/house', [HouseAccountController::class, 'charge'])->whereNumber('order')->middleware(['permission:PAYMENT_TAKE', 'idempotent']);
        Route::post('orders/{order}/closed/{mode}', [OrderController::class, 'closedRemoval'])->whereNumber('order')->whereIn('mode', ['delete', 'return'])->middleware('idempotent');
        Route::get('refunds/order/{order}', [RefundController::class, 'lookup'])->whereNumber('order');
        Route::post('refunds', [RefundController::class, 'store'])->middleware('idempotent');
        Route::get('reports/payments', [ReportController::class, 'payments'])->middleware('permission:REPORTS_VIEW');
        Route::get('reports/catalog', [ReportController::class, 'catalog'])->middleware('permission:REPORTS_VIEW');
        Route::get('reports/run/{key}', [ReportController::class, 'run'])->where('key', '[a-z_]+')->middleware('permission:REPORTS_VIEW');
        Route::get('customers', [DiscountController::class, 'customers'])->middleware('permission:F_IDGC');
        Route::post('customers', [DiscountController::class, 'createCustomer'])->middleware(['permission:F_IDGC', 'idempotent']);
        Route::middleware('permission:NOTICE_MANAGE')->prefix('notices')->group(function () {
            Route::get('/', [NoticeController::class, 'index']);
            Route::post('/', [NoticeController::class, 'store'])->middleware('idempotent');
            Route::delete('{notice}', [NoticeController::class, 'destroy'])->whereNumber('notice')->middleware('idempotent');
        });
        Route::get('order-lists', [OrderListController::class, 'index']);
        Route::get('order-lists/{order}', [OrderListController::class, 'show'])->whereNumber('order');
        Route::post('orders/open', [OrderController::class, 'open'])->middleware(['permission:F_CHO', 'idempotent']);
        Route::post('orders/quick', [OrderController::class, 'quick'])->middleware(['permission:ORDER_QUICK', 'idempotent']);
        Route::post('orders/close', [OrderController::class, 'close'])->middleware('idempotent');

        // One order: read, and every change (each needs the current `revision`; retries carry an Idempotency-Key).
        Route::prefix('orders/{order}')->where(['order' => '[0-9]+'])->group(function () {
            Route::get('/', [OrderController::class, 'show']);
            Route::get('totals', [OrderController::class, 'totals']);
            Route::get('transfer-targets', [OrderWorkflowController::class, 'targets']);
            Route::get('tips', [TipController::class, 'index']);
            Route::post('tips', [TipController::class, 'store'])->middleware(['permission:PAYMENT_TAKE', 'idempotent']);
            Route::post('tips/{tip}/cancel', [TipController::class, 'cancel'])->whereNumber('tip')->middleware(['permission:PAYMENT_TAKE', 'idempotent']);
            Route::get('payments', [PaymentController::class, 'index']);
            Route::post('payments', [PaymentController::class, 'store'])->middleware(['permission:PAYMENT_TAKE', 'idempotent']);
            Route::middleware('idempotent')->group(function () {
                Route::post('items', [OrderController::class, 'addItem']);
                Route::post('comments', [OrderController::class, 'comment']);
                Route::patch('items/{line}', [OrderController::class, 'updateItem'])->whereNumber('line');
                Route::delete('items/{line}', [OrderController::class, 'deleteItem'])->whereNumber('line');
                Route::post('items/{line}/weight', [OrderController::class, 'adjustWeight'])->whereNumber('line');
                Route::post('mix', [OrderController::class, 'mixLink']);
                Route::post('mix/{group}/ratios', [OrderController::class, 'mixRatios'])->whereNumber('group');
                Route::delete('mix/{group}', [OrderController::class, 'mixUnlink'])->whereNumber('group');
                Route::post('fire-next-course', [OrderController::class, 'fireNextCourse']);
                Route::post('fire-course', [OrderController::class, 'fireCourse']);
                Route::post('guests', [OrderController::class, 'addGuest']);
                Route::delete('guests/{guest}', [OrderWorkflowController::class, 'deleteGuest'])->whereNumber('guest');
                Route::post('guest-count', [OrderWorkflowController::class, 'guestCount']);
                Route::post('items/{line}/split', [OrderWorkflowController::class, 'split'])->whereNumber('line');
                Route::post('divide', [OrderWorkflowController::class, 'divide']);
                Route::post('guest-bill', [OrderWorkflowController::class, 'guestBill']);
                Route::post('guest-bill/void', [OrderWorkflowController::class, 'voidGuestBill']);
                Route::post('guest-bill/split', [OrderWorkflowController::class, 'splitBill']);
                Route::post('transfer/waiter', [OrderWorkflowController::class, 'transferWaiter']);
                Route::post('transfer/table', [OrderWorkflowController::class, 'transferTable']);
                Route::post('transfer/items', [OrderWorkflowController::class, 'transferItems']);
                Route::post('tables', [OrderWorkflowController::class, 'setTables']);
                Route::post('convert', [OrderWorkflowController::class, 'convert']);
                Route::post('merge', [OrderWorkflowController::class, 'merge']);
                Route::post('fire', [OrderController::class, 'fire']);
                Route::post('priority', [OrderController::class, 'priority']);
                Route::post('adjustments', [OrderController::class, 'adjustments'])->middleware('permission:F_ID');
                Route::post('discounts', [DiscountController::class, 'preset'])->middleware('permission:F_ID');
                Route::post('discounts/coupon', [DiscountController::class, 'coupon'])->middleware('permission:F_ID');
                Route::post('discounts/flyer', [DiscountController::class, 'flyer'])->middleware('permission:F_ID');
                Route::post('loyalty/identify', [\App\Http\Controllers\Api\LoyaltyController::class, 'identify'])->middleware('permission:F_ID');
                Route::post('loyalty/apply', [\App\Http\Controllers\Api\LoyaltyController::class, 'apply'])->middleware('permission:F_ID');
                Route::delete('loyalty', [\App\Http\Controllers\Api\LoyaltyController::class, 'remove'])->middleware('permission:F_ID');
                Route::post('loyalty/combos', [\App\Http\Controllers\Api\LoyaltyController::class, 'combos'])->middleware('permission:F_ID');
                Route::post('loyalty/receipt', [\App\Http\Controllers\Api\LoyaltyController::class, 'receipt'])->middleware('permission:F_ID');
                Route::post('loyalty/gift-card', [\App\Http\Controllers\Api\LoyaltyController::class, 'giftCard'])->middleware('permission:F_ID');
                Route::post('loyalty/custom-discount', [\App\Http\Controllers\Api\LoyaltyController::class, 'customDiscount'])->middleware('permission:F_ID');
                Route::post('loyalty/topup', [\App\Http\Controllers\Api\LoyaltyController::class, 'topup'])->middleware('permission:PAYMENT_TAKE');
                Route::post('discounts/category', [DiscountController::class, 'category'])->middleware('permission:F_ID');
                Route::delete('discounts/{discount}', [DiscountController::class, 'remove'])->whereNumber('discount');
                Route::post('service-charge', [DiscountController::class, 'serviceCharge'])->middleware('permission:F_ID');
                Route::post('customer', [DiscountController::class, 'bind'])->middleware('permission:F_IDGC');
                Route::delete('customer/{customer}', [DiscountController::class, 'unbind'])->whereNumber('customer');
                Route::post('price-list', [DiscountController::class, 'offSchedule'])->middleware('permission:F_IPS');
                Route::post('items/{line}/price-list', [DiscountController::class, 'linePriceList'])->whereNumber('line')->middleware('permission:F_IPS');
                Route::post('void', [OrderController::class, 'void']);
                Route::post('hold', [OrderController::class, 'hold']);
                Route::post('resume', [OrderController::class, 'resume']);
            });
        });
};

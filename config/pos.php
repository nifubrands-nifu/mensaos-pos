<?php

return [

    /*
    | Thresholds (minutes since an order opened) used to derive a table's
    | traffic-light status. Not specified in the original brief — tune to taste.
    */
    'table_flag_minutes' => (int) env('POS_TABLE_FLAG_MINUTES', 20),
    'table_urgent_minutes' => (int) env('POS_TABLE_URGENT_MINUTES', 35),

    /*
    | Which "Orders" section view modes each role may switch to
    | ('tabs' | 'floor_plan' | 'all_tables' | 'by_waiter').
    |
    | Assumption carried over from the original build: servers get Tabs, Floor
    | Plan and All Tables; By Waiter (which exposes every other server's order
    | detail) is manager-only.
    */
    'role_views' => [
        'manager' => ['tabs', 'floor_plan', 'all_tables', 'by_waiter'],
        'server' => ['tabs', 'floor_plan', 'all_tables'],
    ],

    /* PIN login throttle: N wrong attempts -> lockout for M seconds (per session). */
    'login_max_attempts' => 5,
    'login_lockout_seconds' => 30,

    /*
    | Clocking out while the employee still has open orders:
    |   allow = clock out regardless, warn = ask the employee to confirm, block = refuse.
    */
    'attendance' => [
        'open_orders_on_clock_out' => env('POS_CLOCK_OUT_OPEN_ORDERS', 'warn'),
        'max_shift_hours' => (int) env('POS_MAX_SHIFT_HOURS', 16),   // the most hours one person can have credited in a working day
    ],

    /*
    | Appendix A permission catalogue (code => label) and the default bundle
    | each starter role is seeded with. Roles are only a convenience for
    | seeding — endpoints check the staff_permissions table, not staff.role.
    | F_EFA and F_VPSD are deliberately not in any default bundle.
    */
    'permissions' => [
        'F_CHO' => 'Open orders as waiter',
        'F_COW' => 'Authorise transfer of order to another waiter',
        'F_CMP' => 'Change the number of the table with printed items',
        'F_AOT' => 'Create and edit orders of other waiters',
        'F_OMO' => 'Authorise moving selected items into a new/different order',
        'F_CGC' => 'Change the number of guests',
        'F_DP' => 'Delete printed items from order before printing guest bill',
        'F_CLOR' => 'View closed orders',
        'F_DCO' => 'Delete closed orders (full refund of a closed order)',
        'F_STRN' => 'Perform void by receipt (confirms a closed-order return)',
        'F_REP' => 'Authorise prepayment deletion',
        'F_CCB' => 'Cancel guest bill',
        'F_IDGC' => 'Set surcharge or discount by guest card',
        'F_IDCN' => 'Set surcharge or discount by guest card without swiping',
        'F_ID' => 'Set a surcharge or discount for order',
        'F_IPS' => 'Manage price schedule / sell off-schedule',
        'F_EFA' => 'Allow fractional quantity of product',
        'F_VPSD' => 'View wages on personal page',

        // Added for areas the Order Guide does not cover (Menu Spec: cash register, reports, audit).
        'REPORTS_VIEW' => 'Open reports',
        'AUDIT_VIEW' => 'Read the audit log',
        'CASH_MOVEMENT' => 'Deposit or withdraw cash',
        'CASH_NO_SALE' => 'Open the cash drawer without a sale',
        'CASH_CLOSE_TILL' => 'Close a till shift',
        'CASH_CHANGE_CASHIER' => 'Hand the till to another cashier',
        'REFUND' => 'Return or refund a closed sale',

        // Phase 4: order core.
        'ORDER_QUICK' => 'Open a Quick Receipt (no table, no guest count)',
        'ORDER_CLOSE_UNPAID' => 'Close an order that has items without taking payment',
        'ORDER_VOID' => 'Void a whole order (cancel it, with a reason)',
        'ORDER_SPLIT' => 'Split a whole bill evenly into several guest bills',
        'ORDER_MERGE' => 'Combine two tables or orders into one',
        'BILL_REPRINT' => 'Reprint a bill or receipt that was already printed',

        // Phase 8: payments and plugins.
        'PAYMENT_TAKE' => 'Take a payment on an order',
        'PAYMENT_CANCEL' => 'Cancel a payment that is waiting for the guest',
        'PLUGIN_MANAGE' => 'Install, configure, enable and disable plugins',
        'DEVICE_MANAGE' => 'Add, configure, test and assign devices; retry print jobs; map reader enrolments to staff',
        'KITCHEN_VIEW' => 'Use the kitchen display (preparing, ready, serve, bump, recall)',
        'TEMPLATE_MANAGE' => 'Edit the print templates (receipt, kitchen ticket, delivery ticket, tax receipt)',
        'KITCHEN_COOK' => 'Prepare meals: appears in the chef list on the kitchen display; may stage orders (cooking, ready) and dispatch them',
        'KDS_MANAGE' => 'Kitchen display: set standard times, bump bands, load profiles, voice, reason codes; reset a chef\'s KDS code',
        'KDS_INVENTORY' => 'Kitchen display inventory: write off or move a batch, log storage temperatures, record counts',
        'KDS_REPORTS' => 'Kitchen display: open the visual reports and chef metrics',
        'KITCHEN_DISPATCH' => 'Dispatch ready orders (serve) from the dispatch screen with their own code. Chefs have this automatically',
        'RESERVATION_MANAGE' => 'Create, change, cancel and seat banquets and reservations; use the host stand',
        'FLOOR_LAYOUT' => 'Rearrange the floor plan and manage layout setups',
        'TABLE_ASSIGN' => 'Give waiters their tables or sections, and see every table',
        'GUEST_MANAGE' => 'Edit the guest list and the list of companies',
        'BARCODE_MANAGE' => 'Set item barcodes and print barcode labels',
        'DELIVERY_MANAGE' => 'Create and dispatch delivery (Delco) orders',
        'CASH_OPEN_TILL' => 'Open a till shift (opening amount and comment). Payments need an open shift',
        'SHIFT_CARRY_ORDERS' => 'Move orders that are still open to the next shift when closing a till',
        'HOUSE_ACCOUNT_CHARGE' => 'Settle a bill to a house account (staff to pay, complimentary...)',
        'HOUSE_ACCOUNT_MANAGE' => 'Set up house accounts, record repayments, allow a charge above a limit',
        'CREDIT_APPROVE' => 'Approve, limit and suspend company credit accounts; allow a charge above the limit',
        'CREDIT_CHARGE' => 'Settle a bill to a company credit account and receive payments on it',
        'NOTICE_MANAGE' => 'Post and remove announcements shown on the sign-in screen',
        'SHELF_COOK' => 'Storage control: register a cooked batch of a shelf-life dish and edit it within the edit window',
        'SHELF_WRITEOFF' => 'Storage control: write off expired or spoiled dishes and edit a write-off within the edit window',
        'SHELF_REPORT' => 'Storage control: view the storage control report and the risky operations report',
        'CLOSED_ORDER_CUSTOMER_VIEW' => 'See the customer and banquet details on a closed order',
        'ATTENDANCE_VIEW' => 'Attendance control: view who is clocked in and the day attendance',
        'ATTENDANCE_EDIT' => 'Attendance control: accept hours, edit or delete an attendance',
        'ATTENDANCE_FORCE' => 'Attendance control: force a clock-out and add an attendance by hand',
        'ATTENDANCE_REPORT' => 'Attendance control: run and print the attendance report',
        'DELIVERY_ORDER_CREATE' => 'Create delivery and pickup orders',
        'DELIVERY_ORDER_EDIT' => 'Edit a delivery order in the states that allow it (customer, address, time, items)',
        'DELIVERY_ORDER_CANCEL' => 'Cancel delivery orders (a delivery cancellation reason is recorded)',
        'DELIVERY_ORDER_MANAGE' => 'Run the delivery workflow and make controlled corrections: start preparation, change the order type, reschedule',
        'DELIVERY_PACK' => 'Pack delivery orders: confirm items, bags and seal; reopen packing',
        'DELIVERY_DRIVER' => 'Work as a delivery driver: can be assigned and take custody of orders',
        'DELIVERY_DRIVER_ASSIGN' => 'Assign and reassign drivers and dispatch orders',
        'DELIVERY_DRIVER_SELF_ASSIGN' => 'Assign yourself as the driver',
        'DELIVERY_CLOSE' => 'Record the driver\'s return and close a delivery after the payment and proof checks',
        'DELIVERY_ACTUAL_TIME_EDIT' => 'Enter or correct the actual delivery time',
        'DELIVERY_PROBLEM_MANAGE' => 'Mark or clear a problem on an active delivery',
        'DELIVERY_HIGH_RISK_MANAGE' => 'Mark or clear a customer as high-risk for delivery',
        'DELIVERY_ADDRESS_REFERENCE_EDIT' => 'Assign a delivery zone by hand and add or edit saved addresses',
        'DELIVERY_DISCOUNT_APPLY' => 'Apply discounts, surcharges and a manual delivery-fee override on delivery orders',
        'DELIVERY_EXCEPTION_APPROVE' => 'Approve overrides: dispatch outside the zones, recall an order that is out for delivery, reopen a closed delivery',
        'PAYMENT_PREPAYMENT_DELETE' => 'Reverse a posted prepayment on a delivery or pickup order',
        'PAYMENT_CLOSED_ORDER_VIEW' => 'See payment amounts and customer details on closed delivery orders',
    ],

    /*
    | Totals. The server is the only place money is computed. Percentages are
    | applied to cents with half-up rounding: discount first, then surcharge on
    | the discounted amount, then tax.
    |   tax_rate       percent, 0 = no tax line
    |   tax_inclusive  true = prices already contain tax (it is extracted, total unchanged)
    */
    /*
    | Courses (Order Guide §12). 0 = VIP (right away), then numbered courses; names are what the
    | screen shows, so renaming here renames everywhere. A course number above `max` is folded into
    | course 1 when it is assigned. Courses apply to the order types listed; tabs, quick receipts,
    | take-out and delivery never use them.
    */
    'courses' => [
        'names' => [0 => 'Right away', 1 => 'Starters', 2 => 'Main', 3 => 'Dessert', 4 => 'Beverages'],
        'max' => 4,
        'order_types' => ['table'],
        // null = follow the Back Office "Service rules" (courses are OFF unless a site switches them on); true/false forces it.
        'enabled' => env('POS_COURSES'),
    ],

    // Fractional quantity (Order Guide §9): in_use | not_in_use | weighed_only. Combined with the F_EFA permission.
    'fractional_quantity' => env('POS_FRACTIONAL_QTY', 'in_use'),

    // Show modifier lines as the guest's change from the recipe (+, +N, ×N) instead of absolute counts (Order Guide §5).
    'show_relative_modifier_qty' => (bool) env('POS_RELATIVE_MODIFIER_QTY', true),

    // Guests (Order Guide §3, §15). show_guests=false hides and refuses add/delete guest and guest-count changes.
    // guest_count_locked: changing the count after the order exists needs F_CGC (or a confirming PIN from someone holding it).
    'show_guests' => (bool) env('POS_SHOW_GUESTS', true),
    'guest_count_locked' => (bool) env('POS_GUEST_COUNT_LOCKED', true),

    // An item sent to the kitchen and still not served after this long counts as a problem on the floor plan.
    'cook_flag_minutes' => 25,

    // Kitchen display (Phase 9). A ticket's timer counts down from this; top-priority orders get half.
    // Service modules (Phase 9b).
    // Sign-in screen notices. The licence line comes from POS_LICENSE_EXPIRES (YYYY-MM-DD); leave it empty to show none.
    'notices' => ['max_on_login' => 6, 'max_bookings' => 5],
    'license' => ['expires' => env('POS_LICENSE_EXPIRES'), 'warn_days' => 30, 'warn_days_synced' => 7, 'stale_days' => 30],   // warn_days_synced: for the licence the Back Office reports (it renews monthly)

    'host' => ['arrival_window_minutes' => 20, 'late_after_minutes' => 15, 'reserved_ahead_minutes' => 60, 'wait_minutes_per_party' => 10, 'seat_pending_requests' => false],
    'reservations' => [
        'set_table_minutes' => 90,        // "Time to set the table!" from this long before the start
        'running_out_minutes' => 30,      // a seated party is "running out" this long before its booked time ends
        'default_minutes' => ['reservation' => 120, 'banquet' => 240],
    ],
    // Personal sales figure (Order Guide: shown to F_VPSD holders). basis: order = order totals, item = item lines.
    'sales_figure' => ['basis' => env('POS_SALES_FIGURE_BASIS', 'order'), 'round_down_to' => 100],
    'delivery' => ['statuses' => ['new', 'dispatched', 'delivered'], 'promise_minutes' => 45],

    'kitchen' => [
        // The kitchen and dispatch screens open without a sign-in (they just show the board); every change needs a person's own code.
        'open_station' => (bool) env('POS_KDS_OPEN', true),
        'target_minutes' => (int) env('POS_KITCHEN_TARGET_MINUTES', 12),
        'recall_minutes' => 60,
    ],

    // Discounts and pricing (Order Guide §20, §21).
    'discounts' => [
        // Service charge: a surcharge row added when the first item lands on a new order of these types.
        'service_charge' => [
            'enabled' => (bool) env('POS_SERVICE_CHARGE', false),
            'rates' => [12.5, 10.0],                 // first = default, others = alternates the waiter can switch to
            'order_types' => ['table'],
        ],
        'multi_binding' => (bool) env('POS_MULTI_BINDING', false),                 // more than one customer per order
        'item_choice_at_waiters_discretion' => (bool) env('POS_ITEM_DISCRETION', true),
        'rounding_in_guests_favour' => (bool) env('POS_ROUND_IN_GUESTS_FAVOUR', false),
        'flyer_code' => env('POS_FLYER_CODE', 'FL'),
        'price_list_change_window_hours' => 24,     // price-list controls hide when no list changed within this window
    ],

    // Money. The code is what plugins charge in; the symbol is what the screens show.
    'currency' => env('POS_CURRENCY', 'KES'),
    // Printed on receipts through the Templates ({address}, {phone}, {email}, {tax_pin}).
    'business' => ['address' => env('POS_BUSINESS_ADDRESS', ''), 'phone' => env('POS_BUSINESS_PHONE', ''), 'email' => env('POS_BUSINESS_EMAIL', ''), 'tax_pin' => env('POS_BUSINESS_TAX_PIN', '')],
    'currency_symbol' => env('POS_CURRENCY_SYMBOL', 'KSh'),

    // Payments (Phase 8). Plugins are folders under plugins/ (manifest plugin.json).
    'payments' => [
        'poll_min_seconds' => 3,                // a status poll from the screen never hits the provider more often than this
        'reconcile_after_minutes' => 2,         // payments:reconcile asks the provider about payments pending longer than this
        'cancel_after_seconds' => 60,           // the cashier who started a payment may cancel it only after this; sooner needs PAYMENT_CANCEL
    ],

    // Back Office sync (Phase 11). Leave POS_SYNC_URL empty and the POS runs stand-alone: nothing is queued, nothing is sent.
    // The POS always initiates: it pulls the published configuration and pushes a journal of what happened here.
    // API v1 bearer tokens for the phone apps (a token also dies when the person clocks out).
    // Web Push: who the push service is told is sending (an address the push services can reach you on).
    'push' => ['subject' => env('POS_PUSH_SUBJECT', 'mailto:support@example.com')],
    'tokens' => ['ttl_hours' => (int) env('POS_TOKEN_TTL_HOURS', 16)],

    // Restaurant hub (Phase 1): this machine is the primary POS that holds the database; other tills and phones connect to it.
    'hub' => [
        'role' => env('POS_ROLE', 'primary'),                                  // primary | client (a client till opens the primary's address and runs no database)
        'public_url' => env('POS_HUB_URL'),                                    // the https address phones use, set by the desktop app (e.g. https://192.168.1.20:8443)
        'lan_requires_pairing' => (bool) env('POS_LAN_REQUIRES_PAIRING', true),// a request from another machine must carry a paired device token
        'allow_http_cloud' => (bool) env('POS_ALLOW_HTTP_CLOUD', false),
        'backup_keep' => (int) env('POS_BACKUP_KEEP', 14),
        'pki_dir' => env('POS_PKI_DIR'),                                        // where the desktop app keeps the restaurant's certificate authority
        'backup_dir' => env('POS_BACKUP_DIR'),                                 // empty = storage/app/backups
    ],

    // First-run setup screen: the server address it starts with. For testing this is the Back Office on this machine; set the real cloud address in .env.
    'setup_default_url' => env('POS_SETUP_URL') ?: (env('POS_SYNC_URL') ?: 'http://localhost:8000'),
    // When the cloud address comes from the environment (the customer's own MensaOS address, from the Admin portal), the setup screen shows it and does not let it be typed over.
    'cloud_locked' => (bool) (env('POS_SETUP_URL') ?: env('POS_SYNC_URL')),

    'sync' => [
        'url' => env('POS_SYNC_URL'),                    // e.g. https://backoffice.example.com
        'token' => env('POS_SYNC_TOKEN'),                // the site token from Back Office -> Sites
        'terminal' => env('POS_TERMINAL_CODE', 'POS-1'),
        'auto' => (bool) env('POS_SYNC_AUTO', true),     // run the sync every minute by itself once the till is connected (false = only when someone presses Sync)
        'menu_push' => (bool) env('POS_MENU_PUSH', true),    // send this till's menu to the Back Office within 2 seconds of a change (needs the scheduler: php artisan schedule:work)
        'online_orders' => env('POS_SYNC_ONLINE_ORDERS', true),
        'push_on_close' => (bool) env('POS_SYNC_PUSH_ON_CLOSE', true),   // send a closed sale, void, payment or refund to the Back Office straight away (stock there comes out at once) instead of at the next 30-second run
        'batch' => 200,
        'timeout' => 10,
        'app_version' => env('POS_VERSION', '2026.12.2'),   // numbers and dots, so the Back Office and Admin portal can compare it with the latest release
        // Staff from the Back Office sign in offline from the last list. 0 = for as long as the POS runs without contact; set hours (e.g. 72) to lock them out when it has been out of touch that long.
        'staff_max_age_hours' => (int) env('POS_STAFF_MAX_AGE_HOURS', 0),
    ],

    // Tips and charitable contributions (Phase 17b). Recorded against a payment; never part of the bill or revenue.
    'tips' => [
        'enabled' => (bool) env('POS_TIPS_ENABLED', true),
        'max_percent_of_bill' => (int) env('POS_TIPS_MAX_PERCENT', 100),     // 0 = no ceiling
    ],

    // Reports (Phase 17a). can_select_period = false limits everyone to the current till shift (the MensaOS "CanSelectPeriodInServerReports" switch).
    'reports' => [
        'can_select_period' => (bool) env('POS_REPORTS_SELECT_PERIOD', true),
        'timezone' => env('POS_REPORTS_TZ'),               // days and hours are cut in this zone; empty = the app timezone
        'business_day_start' => env('POS_BUSINESS_DAY_START', '00:00'),   // a trading day that runs past midnight starts at e.g. 05:00
        'max_days' => 92,
        'disabled' => array_filter(array_map('trim', explode(',', (string) env('POS_REPORTS_DISABLED', '')))),   // report keys to hide, e.g. "staff_meals,attendance"
    ],

    'tax_rate' => (float) env('POS_TAX_RATE', 0),
    'tax_inclusive' => (bool) env('POS_TAX_INCLUSIVE', true),

    // How long a stored Idempotency-Key response is replayed (hours).
    'idempotency_ttl_hours' => 24,

    'role_permissions' => [
        'manager' => [
            'F_CHO', 'F_COW', 'F_CMP', 'F_AOT', 'F_OMO', 'F_CGC', 'F_DP', 'F_CLOR', 'F_DCO', 'F_STRN', 'F_REP', 'F_CCB', 'F_IDGC', 'F_IDCN', 'F_ID', 'F_IPS',
            'REPORTS_VIEW', 'AUDIT_VIEW', 'CASH_MOVEMENT', 'CASH_NO_SALE', 'CASH_CLOSE_TILL', 'CASH_CHANGE_CASHIER', 'REFUND',
            'ORDER_QUICK', 'ORDER_CLOSE_UNPAID', 'ORDER_VOID', 'ORDER_SPLIT', 'ORDER_MERGE', 'BILL_REPRINT', 'PAYMENT_TAKE', 'PAYMENT_CANCEL', 'PLUGIN_MANAGE', 'DEVICE_MANAGE', 'TEMPLATE_MANAGE', 'KITCHEN_VIEW', 'KITCHEN_COOK',
            'KDS_MANAGE', 'KDS_INVENTORY', 'KDS_REPORTS',
            'RESERVATION_MANAGE', 'FLOOR_LAYOUT', 'TABLE_ASSIGN', 'GUEST_MANAGE', 'BARCODE_MANAGE', 'DELIVERY_MANAGE', 'NOTICE_MANAGE',
            'CREDIT_APPROVE', 'CREDIT_CHARGE', 'CASH_OPEN_TILL', 'SHIFT_CARRY_ORDERS', 'HOUSE_ACCOUNT_CHARGE', 'HOUSE_ACCOUNT_MANAGE',
            'ATTENDANCE_VIEW', 'ATTENDANCE_EDIT', 'ATTENDANCE_FORCE', 'ATTENDANCE_REPORT', 'SHELF_COOK', 'SHELF_WRITEOFF', 'SHELF_REPORT', 'CLOSED_ORDER_CUSTOMER_VIEW',
            'DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_EDIT', 'DELIVERY_ORDER_CANCEL', 'DELIVERY_ORDER_MANAGE', 'DELIVERY_PACK', 'DELIVERY_DRIVER', 'DELIVERY_DRIVER_ASSIGN', 'DELIVERY_DRIVER_SELF_ASSIGN',
            'DELIVERY_CLOSE', 'DELIVERY_ACTUAL_TIME_EDIT', 'DELIVERY_PROBLEM_MANAGE', 'DELIVERY_HIGH_RISK_MANAGE', 'DELIVERY_ADDRESS_REFERENCE_EDIT', 'DELIVERY_DISCOUNT_APPLY', 'DELIVERY_EXCEPTION_APPROVE',
            'PAYMENT_PREPAYMENT_DELETE', 'PAYMENT_CLOSED_ORDER_VIEW',
        ],
        'server' => ['F_CHO', 'F_ID', 'F_CLOR', 'PAYMENT_TAKE', 'CASH_OPEN_TILL', 'KITCHEN_VIEW', 'RESERVATION_MANAGE', 'DELIVERY_MANAGE',
            'DELIVERY_ORDER_CREATE', 'DELIVERY_ORDER_EDIT', 'DELIVERY_PACK', 'DELIVERY_DRIVER', 'DELIVERY_DRIVER_ASSIGN', 'DELIVERY_DRIVER_SELF_ASSIGN'],
    ],

    /*
    | Dashboard action registry: every button on menu, by data-action id.
    |   href        page the button opens
    |   view        Orders-section view the role needs (role_views)
    |   permission  permission code the employee needs
    |   roles       roles allowed (when a permission code does not fit)
    |   status      available (default) | planned (backend not built yet) | disabled (never in this build)
    |   reason      shown when status is disabled
    |   kind        'session' for lock / power
    | Staff who lack the requirement do not see the button; unbuilt actions show as
    | disabled with a reason instead of doing nothing. The server stays authoritative:
    | the API behind each action repeats its own check.
    */
    'dashboard_actions' => [
        // Team
        'team.personal_page' => ['label' => 'Personal page', 'href' => 'team'],
        'team.messages' => ['label' => 'Messages', 'href' => 'team?tab=messages'],
        // Guests
        'guests.banquets' => ['label' => 'Banquets & reservations', 'href' => 'banquets-reservations', 'permission' => 'RESERVATION_MANAGE'],
        'guests.host' => ['label' => 'Host stand', 'href' => 'host', 'permission' => 'RESERVATION_MANAGE'],
        'guests.credit' => ['label' => 'Credit accounts', 'href' => 'credit-accounts', 'permission' => 'RESERVATION_MANAGE'],
        'guests.delco_orders' => ['label' => 'Delco orders', 'href' => 'delco-orders', 'permission' => 'DELIVERY_MANAGE'],
        'guests.guest_list' => ['label' => 'Guest list', 'href' => 'guests'],
        'guests.companies' => ['label' => 'List of companies', 'href' => 'guests?tab=companies'],
        // Service
        'service.event_tickets' => ['label' => 'Event tickets', 'href' => 'event-tickets', 'permission' => 'PAYMENT_TAKE'],
        'service.table_assign' => ['label' => 'Assign tables to waiters', 'href' => 'table-assignments', 'permission' => 'TABLE_ASSIGN'],
        'service.floor_layout' => ['label' => 'Floor layout', 'href' => 'floor-layout', 'permission' => 'FLOOR_LAYOUT'],
        'service.quick_receipt' => ['label' => 'Quick service', 'permission' => 'ORDER_QUICK'],
        'service.reports' => ['label' => 'Reports', 'href' => 'reports', 'permission' => 'REPORTS_VIEW'],
        'service.out_of_stock' => ['label' => 'Out-of-stock list', 'href' => 'out-of-stock'],
        'service.barcodes' => ['label' => 'Setting and printing barcodes', 'href' => 'barcodes', 'permission' => 'BARCODE_MANAGE'],
        'service.notices' => ['label' => 'Announcements', 'href' => 'notices', 'permission' => 'NOTICE_MANAGE'],
        'service.kitchen' => ['label' => 'Kitchen screen', 'href' => '/kds/', 'permission' => 'KITCHEN_VIEW'],
        'service.storage_control' => ['label' => 'Storage control', 'href' => '/kds/#storage', 'permission' => 'KITCHEN_VIEW'],
        'service.dispatch' => ['label' => 'Dispatch screen', 'href' => '/dispatch/', 'permission' => 'KITCHEN_VIEW'],
        'service.status_board' => ['label' => 'Order status board', 'href' => '/status/', 'permission' => 'KITCHEN_VIEW'],
        // Cash register
        'cash.open_till' => ['label' => 'Open till shift', 'href' => 'till?do=open', 'permission' => 'CASH_OPEN_TILL'],
        'cash.house_accounts' => ['label' => 'House accounts', 'href' => 'house-accounts', 'permission' => 'HOUSE_ACCOUNT_MANAGE'],
        'cash.close_till' => ['label' => 'Close till shift', 'href' => 'till?do=close', 'permission' => 'CASH_CLOSE_TILL'],
        'cash.deposit' => ['label' => 'Deposit', 'href' => 'till?do=deposit', 'permission' => 'CASH_MOVEMENT'],
        'cash.withdraw' => ['label' => 'Withdraw', 'href' => 'till?do=withdraw', 'permission' => 'CASH_MOVEMENT'],
        'cash.closed_orders' => ['label' => 'Closed orders', 'href' => 'order-lists?view=closed'],
        'cash.open_orders' => ['label' => 'Open orders', 'href' => 'order-lists?view=open'],
        'cash.tabs' => ['label' => 'Tabs', 'href' => 'tabs', 'view' => 'tabs'],
        'cash.x_report' => ['label' => 'X report', 'href' => 'reports?report=shift_total&scope=shift', 'permission' => 'REPORTS_VIEW'],
        'cash.no_sale' => ['label' => 'No sale', 'href' => 'till?do=no_sale', 'permission' => 'CASH_NO_SALE'],
        'cash.change_cashier' => ['label' => 'Change cashier', 'href' => 'till?do=handover', 'permission' => 'CASH_CHANGE_CASHIER'],
        'cash.product_return' => ['label' => 'Refund', 'href' => 'till?do=refund', 'permission' => 'REFUND'],
        // Bottom bar
        'nav.back' => ['label' => 'Back', 'href' => '/'],
        'nav.orders' => ['label' => 'Orders', 'href' => 'orders'],
        'nav.plugins' => ['label' => 'Plugins', 'href' => 'plugins', 'permission' => 'PLUGIN_MANAGE'],
        'nav.templates' => ['label' => 'Print templates', 'href' => 'templates', 'permission' => 'TEMPLATE_MANAGE'],
        'nav.tools' => ['label' => 'Tools', 'href' => 'tools', 'permission' => 'DEVICE_MANAGE'],
        // Session controls (end the session, never touch open orders)
        'session.lock' => ['label' => 'Lock screen', 'kind' => 'session'],
    ],

    /*
    | Devices and printing (Phase 10)
    */
    'devices' => [
        'roles' => [
            'kitchen_printer' => ['label' => 'Kitchen printer', 'types' => ['printer']],
            'receipt_printer' => ['label' => 'Receipt printer', 'types' => ['printer']],
            'label_printer' => ['label' => 'Label printer', 'types' => ['printer']],
            'cash_drawer' => ['label' => 'Cash drawer', 'types' => ['cash_drawer', 'printer']],
            'customer_display' => ['label' => 'Customer display', 'types' => ['display']],
            'scanner' => ['label' => 'Barcode scanner', 'types' => ['scanner']],
            'scale' => ['label' => 'Scale', 'types' => ['scale']],
            'payment_terminal' => ['label' => 'Payment terminal', 'types' => ['payment_terminal']],
            'biometric' => ['label' => 'Biometric reader', 'types' => ['biometric']],
        ],
        'print_max_attempts' => 6,
        'print_backoff_seconds' => [5, 15, 60, 180, 600, 1800],
        'connect_timeout' => 2.0,
        'offline_after_seconds' => 180,      // a device that reports in (heartbeat) and goes quiet this long reads as offline
        'discover_max_hosts' => 256,
        'discover_ports' => [9100],
        'paper_chars' => 42,
        'spooler' => env('POS_SPOOLER'),      // windows | cups; empty = by operating system (the desktop app sets windows)
    ],

    'fiscal' => [
        'max_attempts' => 8,
        'backoff_seconds' => [30, 120, 600, 1800, 3600, 7200, 21600, 43200],
    ],
];

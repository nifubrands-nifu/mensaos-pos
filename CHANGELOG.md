## 2026-12-07k
- The advanced menu limit also holds for screens opened by address or from another screen: a person whose designation does not include a management screen (Reports, Tools, Plugins, Host stand, ...) is sent back to the menu. Work screens are never blocked.

## 2026-12-07j
- Out-of-stock list with a count: an item set to "2 remaining" stays on sale and its tile shows "2 left" at the top; the count follows what is on the open order, and orders cannot take more than is left (other open orders' unsent lines count too). When the count reaches 0 the item shows as out of stock and cannot be ordered. Only items with no count, or a count of 0, are greyed out.

## 2026-12-07i
- Removed buttons that did nothing: "Exit to Windows" and the power button on the advanced menu (menu and orders screens), the power button on the sign-in screen, the Banquet button on the order screen, and the Search and Home buttons on the out-of-stock screen. The Plugins and Tools buttons on the orders screen now open their pages. Lock screen remains.

## 2026-12-07h
- Cash drawer: connector, command (standard, real-time, both) and pulse length are settings; "open for" chooses cash sales, cash refunds, cash in/out and no-sale. Cash refunds and cash in/out now open the drawer.
- Sync: when the background scheduler is not running the page ticks every 8 seconds and does the fast Back Office check itself; a connection light (green, amber, red) shows state and waiting sales.
- Licence: a till that has not confirmed its licence for 30 days says so. Trading is never stopped by the licence.
- Splash screen and web manifest (install as an app window).

## 2026-11-30c
- Tests: demo open orders no longer block till-close tests (opt-out `$demoOrders`), fixture plugins load beside the real ones (`pos.plugins_also`), floor layout tests follow the back-office-owns-layout rule.

## Real-time sync with the Back Office
- New `sync:pulse` runs every 2 seconds while online: one heartbeat, and a full pull only when the Back Office `marks` changed (plus a 60 s safety-net pull). Back Office changes reach the till in about 2 s with no Force sync. The existing 30 s `sync:run` is kept. Needs the scheduler (the desktop app runs `schedule:run` each minute).

## Fresh-setup testing
- Setup page: says plainly that the first step needs the internet and signs in to the Back Office; new optional **Site code** (for Back Offices with several sites) is sent with the sign-in.
- New `php artisan pos:reset-setup`: erases the till back to first-run (backup first, refuses while sales are unsent unless `--discard-unsynced`). Only the permission list and plugin entries remain; no user, floor, menu or device.
- Tests: setup with the Back Office unreachable stores nothing and creates no user; setup sends the site code and stores the connection.

## Setup waits for the Back Office data
- After the till connects (sync code or Back Office sign-in), the setup page now shows what is arriving (users, menu items, tables, production places, devices) and goes to sign-in only when users, menu and tables are in. `GET api/install/progress` also nudges a download every few seconds, so this works even before the scheduler is running. If nothing arrives in about 90 seconds it says so and offers Continue.
- If the Back Office has published nothing yet, the page says so.

## Till: gift card series and custom discount (round 6)
- **Loyalty dialog, Gift card…**: after the guest is identified, the cashier enters the gift card number (and PIN). The till asks the Back Office for the card's series, stores it on the order and re-asks for offers with `gift_card_series`, so a gift-card campaign can apply. It only checks the card; the payment is taken as usual. Needs the discount permission (F_ID).
- **Loyalty dialog, Custom discount…**: the cashier enters a percent and a reason. It is refused above the allowance a campaign granted (`custom_discount_percent`), with no reason, without F_ID, or when no campaign allows it. One custom discount per order (a new one replaces it); it is dropped if re-applying offers shows the campaign no longer allows that much, and removed with Remove loyalty. Recorded in the audit log with the reason.
- The Loyalty banner now shows surcharge, gift card and allowance.
- Website orders: a `loyalty.surcharge_cents` from the Back Office becomes an adjustment with sign +1 on the order.
- Plugin contract: `LoyaltyProvider::giftCard($number, $pin)` (default refuses). `POST /orders/{id}/loyalty/gift-card`, `POST /orders/{id}/loyalty/custom-discount`.

## Surcharges, item discounts and custom-discount allowance from campaigns
- A campaign surcharge becomes an order adjustment with sign +1 (kind `loyalty`), so totals, receipt and tax follow the normal path; it is removed and rebuilt whenever loyalty is re-applied.
- Quote lines now carry `mod_cents` (modifier charges) so item discounts can leave modifiers out. `LoyaltyDesk::apply` accepts an optional gift-card series sent with the quote.
- The allowance from a custom-discount action is stored in `order_loyalty.notes.custom_discount_percent`. There is no cashier screen to use it yet.

## Loyalty on website orders
- Website orders carry the signed-in member (`loyalty.guest`), the offers and combos the guest was shown and the discount (`discount_cents`, including points spent). The till puts them on the order exactly like an order identified at the counter, so closing it credits the member's points and records the offers and combos at the Back Office.
- Fix: `order_loyalty.combos` was missing its array cast, so saving combos on an order could fail.
- Fix: an order with a member but no offers still tells the Back Office who the member is.

## Online orders: tabs, choices, settling and eTIMS
- **General QR code**: an order with `as_tab` opens a tab named after the guest with the table number they typed (`Ann · T7`), sent to the kitchen at once.
- **Modifier groups**: the choices the guest made (group code, option) are matched to this till's options by the group's Back Office code and the option name, entered on the line at the guest's prices. A choice this till does not have stops that order from being entered (it is offered again).
- **Auto-settle**: when the website setting is on, money confirmed online (M-Pesa, card) is recorded as the payment and the order settles. The payment belongs to no cashier and no till shift (guests cannot open one), so it never enters a drawer count. If settling fails, the order still reaches the kitchen and its comment says PAID ONLINE, settle at the till.
- **eTIMS for online orders**: `orders.online_etims` carries the website's setting. An online order is reported to eTIMS only when it is on (and an eTIMS plugin is active); other sales are unchanged.

## Online orders from the Back Office websites
- After each pull the till takes new website orders (`GET /api/v1/sync/online-orders`): delivery and collection orders are created as delivery orders (customer, address, promised time, the guest's prices, the delivery fee shown on the site) and sent to the kitchen; dine-in orders open the table (or a named order if the table is taken) and are fired. The order comment records the website number and how it is paid (M-Pesa/card PAID with reference, or cash / card at delivery NOT PAID YET).
- Each order is entered once (`orders.online_ref` is unique), confirmed back, and its progress (preparing, ready, out, completed, cancelled) is reported so the guest's page follows the till. An order that cannot be entered (for example an item this till does not have) is not confirmed and is offered again at the next pull.
- Switch off with `POS_SYNC_ONLINE_ORDERS=false`. The till does not settle the payment itself: take the tender as usual (online-paid orders say PAID in the comment).

## Remaining limits closed (round 2)
- **Test print from the Back Office**: after each pull the till asks the Back Office for pending commands (`GET /api/v1/sync/commands`), prints a test slip on the device (or checks its connection) and reports the result (`POST .../commands/{id}/result`).
- **An option can have its own production place** (modifier_options.production_place_id, set from the Back Office option line `Name | price | default | PLACE`). Such an option prints on that place's ticket and is bumped there, and the sale reports that place so its store pays the stock. An unknown place falls back to the group with a warning.
- **Dispatch screen per station**: a station picker in the header (or `/dispatch/?place=BAR`) shows only the tickets ready at that production place; the choice is remembered on the device.

## Devices and printing managed from the Back Office
- Devices, the jobs they do (receipt printer, default kitchen printer, cash drawer…) and what prints where (production place → printer, duplicates, backup; the default kitchen; receipts) now come from the Back Office and are applied at every sync. A device that belongs to another till is skipped; one of this till's own with the same serial, or the same name, is adopted instead of doubled; one retired in the Back Office is removed here.
- Devices added, changed, assigned or removed on this till, a routing saved, and a device going online or offline are sent to the Back Office (a device gets a code like DEV-AB12CD). Nothing applied from the Back Office is sent back. The first sync after updating announces every device and routing that already exists here.
- A printer on a network is reachable from every till of the site; any other device made here belongs to this till.

## Production place decides everything
- A modifier group comes from the Back Office as "made with the main item" or "made at a production place of its own". Options of the second kind print as their own line on that place's ticket, show on that place's kitchen display and are bumped there.
- Each sold line sends the code of its item's production place, and each option made at its own place sends that place, so the Back Office takes stock from the right store. Categories no longer take part.

## The Back Office is the only source of data
- The POS no longer seeds layouts, tables, menu items, users or rights. `db:seed` creates only the permission catalogue and the plugin registry. The former demo world is `DemoWorldSeeder` (used by the automated tests; run by hand for offline development). A new till connects with its sync code and receives its floor, menu and users from the Back Office.

## Windows installer build kit
- `electron/build-windows.bat` builds the installer .exe in one step on a Windows PC with Laragon; a GitHub Actions workflow builds it in the cloud. The app now passes PHP's extension folder and CA bundle on the command line, so it works from any install folder. Signing is optional.

## Guide batch 5: production places, printers and kitchen display stations
- Production places (Kitchen, Bar, Barista, Bakery…) now come from the Back Office (Catalog > Production places) and each menu item is linked to one there. Sending an order creates one kitchen ticket per place; each prints at its place and shows on its place's kitchen display. The ticket prints the place's name. Items with no place keep using the default kitchen printer. Cancel tickets follow the same split.
- Tools > "Production places and printers": per place choose the printer, an optional backup that prints if the main printer fails (audited as print_backup_used), and any number of duplicate printers that print a copy. The default kitchen printer and the receipt printer have the same duplicate and backup options. A copy that fails is noted on the job and is not repeated.
- Kitchen display: `kitchen-display?place=<code>` opens a station for one place (a bar of stations shows when places are set as stations); a ticket lists the same order's tickets at other places as "Also: Bar · 2 items · waiting/preparing/ready". Each station bumps only its own part. Migration `2028_11_29_000001`.

## Guide batch 4: return receipt and eTIMS credit notes
- A return receipt prints whenever money is paid back: once for a closed-order delete/return (items, amount and method paid back, reason, comment, who authorised) and once per ordinary refund. Closed orders that have refunds get a "Print return receipt" button. New template "Return receipt" under Tools > Templates (switches for items, reason, authoriser, credit-note number, signature line).
- Every refund that succeeds queues a credit note in the tax-reporting ledger (`fiscal_receipts.kind = credit_note`, one per refund, referencing the original sale's authority number when it has one). Partial refunds are reported for the amount refunded; a full refund carries the sale's lines. Shown on Tools > Tax reporting and the fiscal report. Migration `2028_11_28_000001`.
- LIMIT: the bundled eTIMS plugin still cannot talk to KRA (the protocol is not built), so credit notes, like sales, wait as "needs attention" until it is. They are queued and retried, never marked sent.

## Guide batch 3
- Closed orders: "Return order…" and "Delete order…" on the Closed list. Delete needs "Delete closed orders" (F_DCO), or one of F_STRN / F_REP / F_DP confirmed by PIN; it asks for a reason and a detailed comment, pays every payment back (by the method when it can, else recorded as refunded manually), marks the sale voided (so the Back Office takes it off the reports and returns the stock) and is audited. Return does the same and opens a new order with the same items. New rights F_CLOR (view closed orders; default for servers and managers), F_DCO, F_STRN, F_REP.
- Modifier groups can be "prepared separately": their options print as their own kitchen line (with the cooking type) instead of under the main item. Migration `2028_11_27_000003`.

## Guide batch 2
- Kitchen display: a dish's standard time now comes from its recipe's cooking time (peak time while kitchen load is High/Extreme), after a standard set on the POS itself and before the dish group. Migration `2028_11_27_000002`.

## From the MensaOS Development Guide
- After a bill is settled the till returns to the layout the order came from (floor plan, Tabs, take-out list), not the main menu; quick service returns to the menu.
- Order screen: "Repeat selected item" (More menu) copies a sent item with its size, modifiers, course and guest; quick payment buttons under the quick menu; quick menu tabs can be limited to days of the week (migration `2028_11_27_000001`).


# Release Notes

## Licensing: modules follow the Back Office
- The till stores the licensed modules from the Back Office heartbeat and keeps the last answer offline. Kitchen display, attendance, reservations/banquets, delivery and loyalty screens and calls are closed when not licensed; plugins whose module was removed (loyalty/wallet, fiscal, attendance) are switched off at the next heartbeat. Selling screens (order, payment, till, tabs, floor) are never blocked.

## Loyalty 2: wallet payments, combos, e-receipts
- New payment plugin `mensaos-wallet` (switch on under Tools > Plugins and set the wallet program code). Pay from a guest's wallet once they are identified with their QR. With no connection the till can still take it if the wallet allows, the guest reads the code from their app, and the balance known to the till covers it; it is booked when the connection returns. Refunds go back to the wallet in full.
- Loyalty dialog: Check combos (no guest needed), E-receipt… (type the guest's phone; sent by WhatsApp or SMS when the order is paid), Wallet top-up… (needs the take-payment permission). Run `php artisan migrate`.
- The till keeps a small encrypted cache of the guests it has identified, only for offline wallet payments.

## Loyalty plugin (MensaOS Loyalty)
- New plugin type `loyalty` and plugin `mensaos-loyalty` (installed, off by default; switch it on under Tools > Plugins). Run `php artisan migrate` (adds `order_loyalty`).
- Order screen > Discount > Loyalty…: scan the guest's one-time QR (a scanner ends with Enter). The Back Office says who the guest is and what the order earns; the till puts one "Loyalty" discount on the bill. Re-apply after the order changes; Remove loyalty takes it off. Needs the Back Office to be reachable; closing an order never does.
- A closed order carries the guest and the exact campaign versions to the Back Office, which gives bonus points once and takes them back if the order is voided.

## Smart Ops (feeds the Owner app plugin)
- Every sync run sends a live snapshot of the floor to the Back Office: tables and occupancy, open bills, guests, waiters, bills waiting to pay, voids today.
- Sensitive operations (voids, items removed after sending, voided bills, reprints, refunds, no-sales, till shortages, closed-unpaid, discounts, transfers, price and service-charge changes, refused actions) are journalled to the Back Office as `ops.sensitive` events. Reprinting a receipt or tax receipt is now audited.

## Floor is managed in the Back Office
- The till can no longer add, delete, rename or reshape tables or add sections (the API refuses with MANAGED_BY_BACK_OFFICE). The floor editor only drags tables into place; sections and tables come from the Back Office floor sections on every sync.
- A table that leaves a Back Office numbering run is removed from the till unless it has order history; seats and shape follow the Back Office.
- Finishing setup (sync code or sign-in) downloads users, floor, menu and prices straight away.

## Desktop fixes
- Order screen: an item with sizes, modifiers or a mix scheme opens its picker as soon as it is tapped (size, every modifier group, scheme builder). A size must be chosen when the item has sizes.
- Login picture: the configuration pull now waits up to 60 s (the sync tick had cut it to 6 s, so a large picture never arrived). Publish a package in the Back Office after setting the picture.
- Sync runs every 30 seconds (scheduler and open pages).
- Kitchen display and KDS station no longer rebuild the page under a finger or when nothing changed, which swallowed taps on order selection.
- Sessions no longer expire from inactivity (SESSION_LIFETIME default about 10 years); an expired page token is renewed silently and the request repeated once.

## Demo coverage
- `php artisan demo:coverage [--empty]` lists every table with its row count, so you can see what the demo data still leaves empty.

## Permission catalogue from the Back Office
- The staff download now carries the Back Office's permission catalogue; codes this till does not know are added and then granted, so new rights never need a till update. Role and personal permissions are set in the Back Office (HR > Till permissions).

## [Unreleased](https://github.com/laravel/laravel/compare/v12.12.2...12.x)

## [v12.12.2](https://github.com/laravel/laravel/compare/v12.12.1...v12.12.2) - 2026-03-14

* [12.x] Add `APP_NAME` fallback in Slack log channel username by [@hamedelasma](https://github.com/hamedelasma) in https://github.com/laravel/laravel/pull/6762

## [v12.12.1](https://github.com/laravel/laravel/compare/v12.12.0...v12.12.1) - 2026-03-10

* [12.x] Makes imports consistent by [@nunomaduro](https://github.com/nunomaduro) in https://github.com/laravel/laravel/pull/6760

## [v12.12.0](https://github.com/laravel/laravel/compare/v12.11.2...v12.12.0) - 2026-03-09

* Update phpunit version to ^11.5.50 to address CVE by [@PerryvanderMeer](https://github.com/PerryvanderMeer) in https://github.com/laravel/laravel/pull/6746
* [12.x] Add `APP_NAME` fallback in mail config by [@apoorvdarshan](https://github.com/apoorvdarshan) in https://github.com/laravel/laravel/pull/6755
* [12.x] Neutralize DB_URL in default phpunit.xml by [@Husseinadq](https://github.com/Husseinadq) in https://github.com/laravel/laravel/pull/6761

## [v12.11.2](https://github.com/laravel/laravel/compare/v12.11.1...v12.11.2) - 2026-01-19

* [12.x] Update composer dev script to ensure no timeout by [@jackbayliss](https://github.com/jackbayliss) in https://github.com/laravel/laravel/pull/6735
* [12.x] Update jobs/cache migrations by [@jackbayliss](https://github.com/jackbayliss) in https://github.com/laravel/laravel/pull/6736
* [12.x] Remove failed jobs indexes by [@jackbayliss](https://github.com/jackbayliss) in https://github.com/laravel/laravel/pull/6739
* [12.x] Add `APP_URL` fallback in filesystems config by [@KentarouTakeda](https://github.com/KentarouTakeda) in https://github.com/laravel/laravel/pull/6742
* chore: Update outdated GitHub Actions version by [@pgoslatara](https://github.com/pgoslatara) in https://github.com/laravel/laravel/pull/6743

## [v12.11.1](https://github.com/laravel/laravel/compare/v12.11.0...v12.11.1) - 2025-12-23

* Use environment variable for `DB_SSLMODE` - Postgres by [@robsontenorio](https://github.com/robsontenorio) in https://github.com/laravel/laravel/pull/6727
* fix: ensure APP_URL does not have trailing slash in filesystem by [@msamgan](https://github.com/msamgan) in https://github.com/laravel/laravel/pull/6728

## [v12.11.0](https://github.com/laravel/laravel/compare/v12.10.1...v12.11.0) - 2025-11-25

* fix: cookies are not available for subdomains by default by [@joostdebruijn](https://github.com/joostdebruijn) in https://github.com/laravel/laravel/pull/6705
* Fix PHP 8.5 PDO Driver Specific Constant Deprecation by [@RyanSchaefer](https://github.com/RyanSchaefer) in https://github.com/laravel/laravel/pull/6710
* Ignore Laravel compiled views for Vite  by [@QistiAmal1212](https://github.com/QistiAmal1212) in https://github.com/laravel/laravel/pull/6714

## [v12.10.1](https://github.com/laravel/laravel/compare/v12.10.0...v12.10.1) - 2025-11-06

* Update schema URL in package.json by [@robinmiau](https://github.com/robinmiau) in https://github.com/laravel/laravel/pull/6701

## [v12.10.0](https://github.com/laravel/laravel/compare/v12.9.1...v12.10.0) - 2025-11-04

* Add background driver by [@barryvdh](https://github.com/barryvdh) in https://github.com/laravel/laravel/pull/6699

## [v12.9.1](https://github.com/laravel/laravel/compare/v12.9.0...v12.9.1) - 2025-10-23

* [12.x] Replace Bootcamp with Laravel Learn by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6692
* [12.x] Comment out CLI workers for fresh applications by [@timacdonald](https://github.com/timacdonald) in https://github.com/laravel/laravel/pull/6693

## [v12.9.0](https://github.com/laravel/laravel/compare/v12.8.0...v12.9.0) - 2025-10-21

**Full Changelog**: https://github.com/laravel/laravel/compare/v12.8.0...v12.9.0

## [v12.8.0](https://github.com/laravel/laravel/compare/v12.7.1...v12.8.0) - 2025-10-20

* [12.x] Makes test suite using broadcast's `null` driver by [@nunomaduro](https://github.com/nunomaduro) in https://github.com/laravel/laravel/pull/6691

## [v12.7.1](https://github.com/laravel/laravel/compare/v12.7.0...v12.7.1) - 2025-10-15

* Added `failover` driver to the `queue` config comment.  by [@sajjadhossainshohag](https://github.com/sajjadhossainshohag) in https://github.com/laravel/laravel/pull/6688

## [v12.7.0](https://github.com/laravel/laravel/compare/v12.6.0...v12.7.0) - 2025-10-14

**Full Changelog**: https://github.com/laravel/laravel/compare/v12.6.0...v12.7.0

## [v12.6.0](https://github.com/laravel/laravel/compare/v12.5.0...v12.6.0) - 2025-10-02

* Fix setup script by [@goldmont](https://github.com/goldmont) in https://github.com/laravel/laravel/pull/6682

## [v12.5.0](https://github.com/laravel/laravel/compare/v12.4.0...v12.5.0) - 2025-09-30

* [12.x] Fix type casting for environment variables in config files by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6670
* Fix CVEs affecting vite by [@faissaloux](https://github.com/faissaloux) in https://github.com/laravel/laravel/pull/6672
* Update .editorconfig to target compose.yaml by [@fredikaputra](https://github.com/fredikaputra) in https://github.com/laravel/laravel/pull/6679
* Add pre-package-uninstall script to composer.json by [@cosmastech](https://github.com/cosmastech) in https://github.com/laravel/laravel/pull/6681

## [v12.4.0](https://github.com/laravel/laravel/compare/v12.3.1...v12.4.0) - 2025-08-29

* [12.x] Add default Redis retry configuration by [@mateusjatenee](https://github.com/mateusjatenee) in https://github.com/laravel/laravel/pull/6666

## [v12.3.1](https://github.com/laravel/laravel/compare/v12.3.0...v12.3.1) - 2025-08-21

* [12.x] Bump Pint version by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6653
* [12.x] Making sure all related processed are closed when terminating the currently command by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6654
* [12.x] Use application name from configuration by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6655
* Bring back postAutoloadDump script by [@jasonvarga](https://github.com/jasonvarga) in https://github.com/laravel/laravel/pull/6662

## [v12.3.0](https://github.com/laravel/laravel/compare/v12.2.0...v12.3.0) - 2025-08-03

* Fix Critical Security Vulnerability in form-data Dependency by [@izzygld](https://github.com/izzygld) in https://github.com/laravel/laravel/pull/6645
* Revert "fix" by [@RobertBoes](https://github.com/RobertBoes) in https://github.com/laravel/laravel/pull/6646
* Change composer post-autoload-dump script to Artisan command by [@lmjhs](https://github.com/lmjhs) in https://github.com/laravel/laravel/pull/6647

## [v12.2.0](https://github.com/laravel/laravel/compare/v12.1.0...v12.2.0) - 2025-07-11

* Add Vite 7 support by [@timacdonald](https://github.com/timacdonald) in https://github.com/laravel/laravel/pull/6639

## [v12.1.0](https://github.com/laravel/laravel/compare/v12.0.11...v12.1.0) - 2025-07-03

* [12.x] Disable nightwatch in testing by [@laserhybiz](https://github.com/laserhybiz) in https://github.com/laravel/laravel/pull/6632
* [12.x] Reorder environment variables in phpunit.xml for logical grouping by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6634
* Change to hyphenate prefixes and cookie names by [@u01jmg3](https://github.com/u01jmg3) in https://github.com/laravel/laravel/pull/6636
* [12.x] Fix type casting for environment variables in config files by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6637

## [v12.0.11](https://github.com/laravel/laravel/compare/v12.0.10...v12.0.11) - 2025-06-10

**Full Changelog**: https://github.com/laravel/laravel/compare/v12.0.10...v12.0.11

## [v12.0.10](https://github.com/laravel/laravel/compare/v12.0.9...v12.0.10) - 2025-06-09

* fix alphabetical order by [@Khuthaily](https://github.com/Khuthaily) in https://github.com/laravel/laravel/pull/6627
* [12.x] Reduce redundancy and keeps the .gitignore file cleaner by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6629
* [12.x] Fix: Add void return type to satisfy Rector analysis by [@Aluisio-Pires](https://github.com/Aluisio-Pires) in https://github.com/laravel/laravel/pull/6628

## [v12.0.9](https://github.com/laravel/laravel/compare/v12.0.8...v12.0.9) - 2025-05-26

* [12.x] Remove apc by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6611
* [12.x] Add JSON Schema to package.json by [@martinbean](https://github.com/martinbean) in https://github.com/laravel/laravel/pull/6613
* Minor language update by [@woganmay](https://github.com/woganmay) in https://github.com/laravel/laravel/pull/6615
* Enhance .gitignore to exclude common OS and log files by [@mohammadRezaei1380](https://github.com/mohammadRezaei1380) in https://github.com/laravel/laravel/pull/6619

## [v12.0.8](https://github.com/laravel/laravel/compare/v12.0.7...v12.0.8) - 2025-05-12

* [12.x] Clean up URL formatting in README by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6601

## [v12.0.7](https://github.com/laravel/laravel/compare/v12.0.6...v12.0.7) - 2025-04-15

* Add `composer run test` command by [@crynobone](https://github.com/crynobone) in https://github.com/laravel/laravel/pull/6598
* Partner Directory Changes in ReadME by [@joshcirre](https://github.com/joshcirre) in https://github.com/laravel/laravel/pull/6599

## [v12.0.6](https://github.com/laravel/laravel/compare/v12.0.5...v12.0.6) - 2025-04-08

**Full Changelog**: https://github.com/laravel/laravel/compare/v12.0.5...v12.0.6

## [v12.0.5](https://github.com/laravel/laravel/compare/v12.0.4...v12.0.5) - 2025-04-02

* [12.x] Update `config/mail.php` to match the latest core configuration by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6594

## [v12.0.4](https://github.com/laravel/laravel/compare/v12.0.3...v12.0.4) - 2025-03-31

* Bump vite from 6.0.11 to 6.2.3 - Vulnerability patch by [@abdel-aouby](https://github.com/abdel-aouby) in https://github.com/laravel/laravel/pull/6586
* Bump vite from 6.2.3 to 6.2.4 by [@thinkverse](https://github.com/thinkverse) in https://github.com/laravel/laravel/pull/6590

## [v12.0.3](https://github.com/laravel/laravel/compare/v12.0.2...v12.0.3) - 2025-03-17

* Remove reverted change from CHANGELOG.md by [@AJenbo](https://github.com/AJenbo) in https://github.com/laravel/laravel/pull/6565
* Improves clarity in app.css file by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6569
* [12.x] Refactor: Structural improvement for clarity by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6574
* Bump axios from 1.7.9 to 1.8.2 - Vulnerability patch by [@abdel-aouby](https://github.com/abdel-aouby) in https://github.com/laravel/laravel/pull/6572
* [12.x] Remove Unnecessarily [@source](https://github.com/source) by [@AhmedAlaa4611](https://github.com/AhmedAlaa4611) in https://github.com/laravel/laravel/pull/6584

## [v12.0.2](https://github.com/laravel/laravel/compare/v12.0.1...v12.0.2) - 2025-03-04

* Make the github test action run out of the box independent of the choice of testing framework by [@ndeblauw](https://github.com/ndeblauw) in https://github.com/laravel/laravel/pull/6555

## [v12.0.1](https://github.com/laravel/laravel/compare/v12.0.0...v12.0.1) - 2025-02-24

* [12.x] prefer stable stability by [@pataar](https://github.com/pataar) in https://github.com/laravel/laravel/pull/6548

## [v12.0.0 (2025-??-??)](https://github.com/laravel/laravel/compare/v11.0.2...v12.0.0)

Laravel 12 includes a variety of changes to the application skeleton. Please consult the diff to see what's new.

## Setup, default Admin, sync status
- First-run server connection page, username/password sign-in, default Admin (adopted on staff sync), Tools sync card with Force sync, force-sync flag from the Back Office heartbeat.

## Sync status you can trust, and order-screen wording
- Tools > Sync now says what is really happening: not tried yet, no answer from the Back Office (with the last try's message), or connected but nothing published yet. Heartbeat failures are shown. A sync that fails unexpectedly is recorded instead of leaving the card on "waiting". `sync/tick` no longer stops if the cache cannot lock.
- Order screen totals: the always-visible "Advance payment" row is gone (Advance Payment is for Reservations and Banqueting). Part payments show as "Paid so far" and "Balance due" only when something has been paid.

## Split payments
- Pay screen now explains paying one bill with several methods (e.g. 100 cash, 50 M-Pesa, 50 card), the button shows what is left after this part, and each part confirms before the screen reopens on the remainder.

## Delco
- Delco board shows part-payment and the balance (was "Paid" after any payment); "Delivered" offers payment first when money is still owed; dispatching serves the ready food so the status board and kitchen screens clear it.

## Delivery and pickup management
- Lifecycle, zones and fees, kitchen workload, driver assignment, returns, close and cancel with reasons, problem flags, high-risk customers, audit trail, and 17 permissions defined in the Back Office. Migration `2028_11_01_000001_delivery_management`. Tests: `DeliveryManagementTest`.

## Attendance control, storage control, closed orders, reservations
- Migrations `2028_11_10_000001_attendance_control`, `2028_11_12_000001_shelf_life`, `2028_11_15_000001_order_service_extras`. Tests: `AttendanceControlTest`, `ShelfLifeTest`, `OrderServiceExtrasTest`.

## Demo data for the newer modules
- `demo:extras` loads guests with consent, delivery orders, storage batches and events, schedules with accepted attendance and external order numbers; `demo:history` runs it unless `--no-extras`.


## Kitchen, quick service, floor plan, login picture and menu sync
- Delco orders: the attendance "not voided" scope no longer breaks queries on a database that has not run the attendance migration yet; the permission-code widening migration runs before the others.
- Quick service orders appear on the Tabs screen (blank name on "+" opens one at once and goes straight to order taking).
- Head chef / chef come from Back Office rights (KDS_MANAGE = head chef, KITCHEN_COOK = chef); the KDS role setter refuses a change that contradicts them.
- Kitchen reports (KDS > Reports > Detailed kitchen reports, CSV download): shift, production, wastage, batch, write-offs, order prep times, order prep by chef, kitchen efficiency.
- Floor plan editor: at most 200 tables per layout, counter on the Add table button.
- Sign-in picture from the Back Office on the login screen's left panel (/api/login-image).
- `menu:push` (scheduled every 2 seconds when sync is on; `POS_MENU_PUSH=false` to stop) sends this till's menu to the Back Office when it changed. It needs `php artisan schedule:work` (or the scheduler running every minute).

## No local admin
- Setup no longer asks for an Admin PIN and the till makes no user of its own (no boot-time Admin, `pos:ensure-admin` does nothing). After the sync code or server address is added, the staff list is downloaded straight away; the System Admin from the Back Office signs in on the login screen ("System administrator sign in", Back Office username and password). Everyone else signs in by PIN.

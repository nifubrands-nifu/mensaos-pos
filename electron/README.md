# MensaOS POS desktop (Phase 1)

An Electron shell around the existing Laravel POS. It adds no business logic: it starts the bundled PHP and SQLite, opens the till, and gives phones and other tills a secure way in.

## What it does
- **First run**: choose *Main till* or *Another till*.
- **Main till**: runs `php artisan migrate`, starts PHP on `127.0.0.1` only (never the network), runs Laravel's scheduler every minute (sync, printing, nightly backup), and shows the activation screen until the cloud address and the one-time code from Back Office → Sites → *Activation code* are accepted. The first menu/staff download starts straight away.
- **HTTPS gateway for phones** (`src/gateway.js`): listens on `:8443` (https) and `:8080` (http, certificate download and redirect only). It tells PHP who the real caller was (`X-Hub-Client-Ip`) and throws away any such header a caller sends, so a phone cannot pose as the till. PHP refuses unpaired machines (`LanGuard`).
- **Own certificate authority** (`src/pki.js`): one CA per restaurant, made once; the server certificate is re-issued automatically if the till's address changes, so phones keep trusting it.
- **Pairing**: *Till → Connect a waiter phone…* shows a QR and a 10-minute one-time code. The phone installs the CA once (`http://<till-ip>:8080/ca.crt`), opens `/pair`, and keeps a device token. *Connect another till…* does the same for a client till.
- **Another till**: runs no database. It pins the main till's CA (shown at pairing), sends its device token with every request, and opens the main till's address.
- **Backups**: `pos:backup` nightly at 03:30 (verified, 14 kept); *Back up now*, *Open backup folder*, *Restore a backup…* (stops the till, keeps a `pre-restore` copy).
- **Auto-update** via `electron-updater` (installs on the next quit, never mid-service). Set `POS_UPDATE_URL`.
- Kiosk mode: set `"kiosk": true` in `desktop.json` (in the app's data folder).

## Hardware (Phase 1)
- **Printers**: network (port 9100) as before; on Windows, any printer installed on the PC (USB, shared) through the Windows spooler in raw mode (`resources/windows/raw-print.ps1`, pick it in Tools → Add printer). Printers belong to the *main* till; tills and phones print through it.
- **Cash drawer**: kicked through the receipt printer when a cash payment is taken and when a till opens (as before).
- **Barcode scanner**: USB/Bluetooth keyboard-style scanners work at the order screen (`scanner.js`); the first scan marks the scanner as proven.
- **Customer display**: *Till → Customer display* (F10) opens it full screen on the second monitor.
- **Check**: Tools → hardware check (`GET /api/tools/hardware`, `POST /api/tools/hardware/check {slips:true}`) lists each role as ok / unverified / fail / missing; a till is *ready* when the receipt printer works.

## Backup till
- Pair a second PC as *Backup till* (main till: *Till → Connect a backup till…*). It also works as a normal client till.
- Every 5 minutes it copies the main till's database (a verified, consistent snapshot) and the certificate authority, and tells the main till its own address.
- **Promote** (*Till → Promote to main till…*): installs the copy (keeping the old local database), makes this PC the main till, raises the *epoch*. The Back Office refuses any till reporting an older epoch, so the old main till can never write into the cloud again; when it comes back it tells its owner it was replaced.
- Other tills follow automatically (they learn the backup's address from the main till, and move when the main till is down and the backup answers with a higher epoch). Phones already paired keep their device tokens (they are in the copy) but must open the new address once; the certificate is signed by the same CA so no new install is needed.
- Limit: sales made after the last 5-minute copy are not in the takeover database (the cloud has most of them as sync events, but there is no merge yet).

## Build (Windows): one command
On your Windows PC (Laragon with PHP 8.3, Composer, Node 20+): double-click `electron\build-windows.bat` (or `powershell -ExecutionPolicy Bypass -File electron\build-windows.ps1`). It copies the project to `C:\mensaos-build` (yours is untouched), installs production packages, bundles Laragon's PHP with a generated `php.ini`, runs the desktop tests and builds `MensaOS-POS-Setup-<version>.exe` onto your Desktop. Options: `-Php`, `-SkipTests`, `-UpdateUrl`, `-Out`. Without a code-signing certificate Windows SmartScreen warns on first run.
Alternative: GitHub > Actions > "Build MensaOS POS (Windows installer)" > Run workflow builds it on GitHub and attaches the .exe (secrets `POS_UPDATE_URL`, `WIN_CSC_LINK`, `WIN_CSC_KEY_PASSWORD` are optional).

## Build (Windows): by hand
1. In the Laravel project: `composer install --no-dev --optimize-autoloader`.
2. Put PHP 8.3 NTS x64 in `electron/resources/php/` (`php.exe`) with a `php.ini` enabling `pdo_sqlite sqlite3 mbstring openssl curl fileinfo gd`.
3. `cd electron && npm install && npm test && npm run dist` (set `WIN_CSC_LINK`, `WIN_CSC_KEY_PASSWORD`, `POS_UPDATE_URL`).

## Honest status
Written without being able to run Electron, npm, or Windows. **Tested**: `node --test test/*.test.js` (gateway, replica copier, pinned-CA client over real TLS, on plain Node: 7 pass). **Syntax-checked only**: everything else here, including the certificate maker (needs `node-forge`), the QR (`qrcode-generator`), PHP supervision, the Laravel environment overrides (`LARAVEL_STORAGE_PATH`, `APP_*_CACHE`) and the packaging config.
**Not built yet**: no tray/exit PIN in kiosk mode; no printer, drawer, scanner or display was tested against real hardware (the Windows raw-print script has never run on Windows); the backup/promotion flow has never run end to end; restoring a replaced till from the cloud (the cloud holds sales events, not full order state); offline licence check (Phase 2); iPhone certificate install uses a profile and needs a guided page.

## Splash screen
The till shows a branded splash (`ui/splash.html`, `src/splash.js`) while PHP, the database and the gateway start. It stays up at least 1.5 s and closes when the till window has something to show (or when startup fails, before the error box). The installer uses the MensaOS sidebar and header images in `build/*.bmp` (replace them to rebrand; sidebar 164x314, header 150x57, 24-bit BMP).

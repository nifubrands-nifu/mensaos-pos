<?php

namespace App\Services\Devices;

use App\Exceptions\ApiException;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\PrintJob;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Support\Str;

/**
 * The device registry: add, configure, test, identify, assign and monitor. Hardware is reached only through
 * Transport, so nothing here can hang the register for longer than the connect timeout, and a result is only
 * ever "ok" when the device really answered.
 */
class DeviceService
{
    public function __construct(private readonly Transport $transport, private readonly PrintRenderer $renderer, private readonly CupsSpooler $cups) {}

    // ------------------------------------------------------------------ registry

    /** @param array<string, mixed> $in */
    public function save(array $in, ?Device $device = null, ?int $actor = null): Device
    {
        $type = $in['type'] ?? $device?->type;
        if (! isset(Device::TYPES[$type])) {
            throw new ApiException('Choose a device type.', 'VALIDATION_FAILED', 422);
        }
        $name = trim((string) ($in['name'] ?? $device?->name ?? ''));
        if ($name === '') {
            throw new ApiException('Give the device a name.', 'VALIDATION_FAILED', 422);
        }
        $host = array_key_exists('host', $in) ? trim((string) $in['host']) : $device?->host;
        if ($host !== null && $host !== '' && ! filter_var($host, FILTER_VALIDATE_IP) && ! preg_match('/^[a-z0-9]([a-z0-9.-]{0,118}[a-z0-9])?$/i', $host)) {
            throw new ApiException('The address must be an IP address or a host name.', 'VALIDATION_FAILED', 422);
        }
        $port = isset($in['port']) && $in['port'] !== '' ? (int) $in['port'] : $device?->port;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            throw new ApiException('The port must be between 1 and 65535.', 'VALIDATION_FAILED', 422);
        }
        $settings = array_merge($device?->settings ?? [], array_intersect_key((array) ($in['settings'] ?? []), array_flip(['paper_chars', 'drawer_pin', 'drawer_command', 'drawer_pulse', 'drawer_open_on', 'note', 'baud', 'model', 'profile', 'queue', 'folder'])));
        $driver = (string) ($in['driver'] ?? $device?->driver ?? ($type === 'printer' ? 'escpos-network' : 'generic'));
        if ($driver === 'cups') {
            if (! CupsSpooler::validName((string) ($settings['queue'] ?? ''))) {
                throw new ApiException('Choose one of the printers installed on the POS machine.', 'VALIDATION_FAILED', 422);
            }
        } else {
            unset($settings['queue']);
        }
        if ($driver === 'file') {
            $settings['folder'] = $this->cleanFolder((string) ($settings['folder'] ?? ''));
        } else {
            unset($settings['folder']);
        }
        if (isset($settings['drawer_command'])) {
            $settings['drawer_command'] = in_array($settings['drawer_command'], ['escp', 'dle', 'escp_both'], true) ? $settings['drawer_command'] : 'escp';
        }
        if (isset($settings['drawer_pin'])) {
            $settings['drawer_pin'] = (int) $settings['drawer_pin'] === 1 ? 1 : 0;
        }
        if (isset($settings['drawer_pulse'])) {
            $settings['drawer_pulse'] = max(20, min(500, (int) $settings['drawer_pulse']));
        }
        if (isset($settings['drawer_open_on'])) {
            $settings['drawer_open_on'] = array_values(array_intersect(self::DRAWER_EVENTS, array_map('strval', (array) $settings['drawer_open_on'])));
        }
        if (isset($settings['profile'])) {
            $settings['profile'] = preg_match('/^[A-Za-z0-9_.-]{1,40}$/', (string) $settings['profile']) ? (string) $settings['profile'] : 'default';
        }
        if (isset($settings['paper_chars'])) {
            $settings['paper_chars'] = max(24, min(80, (int) $settings['paper_chars']));
        }

        $data = [
            'name' => mb_substr($name, 0, 80), 'type' => $type, 'driver' => $driver,
            'host' => $host === '' ? null : $host, 'port' => $port ?? ($type === 'printer' && ! in_array($driver, ['cups', 'file'], true) ? 9100 : null),
            'serial' => array_key_exists('serial', $in) ? ($in['serial'] ?: null) : $device?->serial, 'settings' => $settings,
            'enabled' => array_key_exists('enabled', $in) ? (bool) $in['enabled'] : ($device?->enabled ?? true),
        ];
        if ($device) {
            $device->update($data);
        } else {
            // A network device is reached by every till of the site; anything else (a printer plugged into this till) belongs to this till.
            $own = in_array($driver, ['cups', 'file', 'generic'], true) || $host === null || $host === '';
            $device = Device::create($data + ['heartbeat_token' => Str::random(40), 'terminal_code' => $own && $type !== 'payment_terminal' ? (string) config('pos.sync.terminal') : null]);
        }
        \App\Services\Sync\DeviceSync::announce($device);
        AuditLogger::log(AuditEvents::DEVICE_SAVED, null, ['device_id' => $device->id, 'name' => $device->name, 'type' => $device->type], null, $actor, ['entity_type' => 'device', 'entity_id' => $device->id]);

        return $device;
    }

    /** Removing a device only unassigns it; print jobs that used it stay as history. */
    public function remove(Device $device, ?int $actor = null): void
    {
        DeviceAssignment::where('device_id', $device->id)->delete();
        $code = $device->external_code;
        $id = $device->id;
        $name = $device->name;
        \App\Models\PrinterRoute::where('device_id', $id)->delete();
        $device->delete();
        $code && \App\Services\Sync\DeviceSync::announceRemoved($code);
        AuditLogger::log(AuditEvents::DEVICE_REMOVED, null, ['device_id' => $id, 'name' => $name], null, $actor, ['entity_type' => 'device', 'entity_id' => $id]);
    }

    public function assign(string $role, ?Device $device, ?int $actor = null): void
    {
        $roles = config('pos.devices.roles', []);
        if (! isset($roles[$role])) {
            throw new ApiException('Unknown role.', 'VALIDATION_FAILED', 422);
        }
        $before = DeviceAssignment::where('role', $role)->value('device_id');
        if ($device === null) {
            DeviceAssignment::where('role', $role)->delete();
        } else {
            if (! in_array($device->type, $roles[$role]['types'], true)) {
                throw new ApiException($roles[$role]['label'].' needs a '.implode(' or ', array_map(fn ($t) => strtolower(Device::TYPES[$t]), $roles[$role]['types'])).'.', 'VALIDATION_FAILED', 422);
            }
            DeviceAssignment::updateOrCreate(['role' => $role], ['device_id' => $device->id]);
        }
        foreach (array_unique(array_filter([$before, $device?->id])) as $id) {   // the device that lost the job and the one that got it
            ($d = Device::find($id)) && \App\Services\Sync\DeviceSync::announce($d);
        }
        AuditLogger::log(AuditEvents::DEVICE_ASSIGNED, null, ['role' => $role, 'device_id' => $device?->id], null, $actor, ['entity_type' => 'device', 'entity_id' => $device?->id]);
    }

    /** The enabled device that holds a role, or null. A disabled or removed device is simply not there. */
    public function forRole(string $role): ?Device
    {
        $a = DeviceAssignment::where('role', $role)->first();

        return $a ? Device::where('enabled', true)->find($a->device_id) : null;
    }

    // ------------------------------------------------------------------ talking to the device

    /** Sends bytes to a network device and records the outcome as its status. @throws DeviceException */
    public function send(Device $device, string $bytes): void
    {
        if ($device->driver === 'file') {
            return;   // a virtual printer has no drawer and takes text (see writeText), never printer bytes
        }
        if ($device->driver !== 'cups' && (! $device->host || ! $device->port)) {
            throw new DeviceException($device->name.' has no address yet.');
        }
        try {
            if ($device->driver === 'cups') {
                $this->cups->send((string) $device->setting('queue', ''), $bytes);
            } else {
                $this->transport->send($device->host, (int) $device->port, $bytes, (float) config('pos.devices.connect_timeout', 2.0));
            }
        } catch (DeviceException $e) {
            $device->forceFill(['status' => 'offline', 'status_message' => mb_substr($e->getMessage(), 0, 250), 'last_checked_at' => now()])->save();
            throw $e;
        }
        $device->forceFill(['status' => 'online', 'status_message' => null, 'last_seen_at' => now(), 'last_checked_at' => now()])->save();
    }

    /** @return array{ok: bool, message: string} */
    public function test(Device $device, ?int $actor = null): array
    {
        if ($device->driver === 'file') {
            $r = $this->folderOk($device);
        } elseif ($device->driver === 'cups') {
            $r = $this->cups->status((string) $device->setting('queue', ''));
        } elseif (in_array($device->driver, ['escpos-network', 'tcp'], true) && $device->host && $device->port) {
            $ok = $this->transport->probe($device->host, (int) $device->port, (float) config('pos.devices.connect_timeout', 2.0));
            $r = $ok ? ['ok' => true, 'message' => "Connected to {$device->host}:{$device->port}. That only shows the printer is reachable; use Print test slip to confirm it prints."] : ['ok' => false, 'message' => "Nothing answered at {$device->host}:{$device->port}."];
        } elseif ($device->last_seen_at && $device->last_seen_at->gt(now()->subSeconds((int) config('pos.devices.offline_after_seconds', 180)))) {
            $r = ['ok' => true, 'message' => 'The device reported in '.$device->last_seen_at->diffForHumans().'.'];
        } else {
            $r = ['ok' => false, 'message' => $device->host ? 'This kind of device cannot be tested from the server yet, and it has not reported in recently.' : 'No address is set and the device has not reported in recently.'];
        }
        $device->forceFill(['status' => $r['ok'] ? 'online' : 'offline', 'status_message' => $r['ok'] ? null : $r['message'], 'last_checked_at' => now()]
            + ($r['ok'] ? ['last_seen_at' => now()] : []))->save();
        AuditLogger::log(AuditEvents::DEVICE_TESTED, null, ['device_id' => $device->id, 'ok' => $r['ok']], null, $actor, ['entity_type' => 'device', 'entity_id' => $device->id]);

        return $r;
    }

    /** Makes the physical device show which one it is (a printer prints a slip). @return array{ok: bool, message: string} */
    public function identify(Device $device, ?int $actor = null): array
    {
        if ($device->type !== 'printer') {
            return ['ok' => false, 'message' => 'Only printers can identify themselves from here.'];
        }
        if ($device->driver === 'file') {
            try {
                $path = $this->writeText($device, $this->renderer->text(new PrintJob(['kind' => 'test', 'payload' => ['device' => $device->name]]), (int) $device->setting('paper_chars', config('pos.devices.paper_chars', 42))), 'test');
                $r = ['ok' => true, 'message' => 'A test file was written: '.basename($path)];
            } catch (DeviceException $e) {
                $r = ['ok' => false, 'message' => $e->getMessage()];
            }
            AuditLogger::log(AuditEvents::DEVICE_IDENTIFIED, null, ['device_id' => $device->id, 'ok' => $r['ok']], null, $actor, ['entity_type' => 'device', 'entity_id' => $device->id]);

            return $r;
        }
        try {
            $slip = $this->renderer->render(new PrintJob(['kind' => 'test', 'payload' => ['device' => $device->name]]), (int) $device->setting('paper_chars', config('pos.devices.paper_chars', 42)), (string) $device->setting('profile', 'default'));
            $this->send($device, $slip);
            $r = ['ok' => true, 'message' => 'A test slip was sent. Check that it came out of the right printer.'];
        } catch (DeviceException $e) {
            $r = ['ok' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            // Not a printer problem: the slip could not even be built (for example the printing library is missing).
            $missing = str_contains($e->getMessage(), 'Mike42') || $e instanceof \Error && str_contains($e->getMessage(), 'not found');
            $r = ['ok' => false, 'message' => $missing ? 'The printing library is not installed on this POS. Run "composer install" in the POS folder, then try again.' : 'The test slip could not be made: '.mb_substr($e->getMessage(), 0, 160)];
            $device->forceFill(['status' => 'offline', 'status_message' => $r['message'], 'last_checked_at' => now()])->save();
        }
        AuditLogger::log(AuditEvents::DEVICE_IDENTIFIED, null, ['device_id' => $device->id, 'ok' => $r['ok']], null, $actor, ['entity_type' => 'device', 'entity_id' => $device->id]);

        return $r;
    }

    // ------------------------------------------------------------------ the virtual printer (a folder of text files)

    public static function defaultFolder(): string
    {
        return storage_path('app/virtual-printer');
    }

    /** Empty means the default folder; otherwise an absolute path without tricks. @throws ApiException */
    private function cleanFolder(string $f): string
    {
        $f = trim($f);
        if ($f === '') {
            return '';
        }
        if (str_contains($f, '..') || str_contains($f, "\0") || ! preg_match('#^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $f)) {
            throw new ApiException('Give the full path of the folder, for example /home/pos/receipts or C:\\Receipts.', 'VALIDATION_FAILED', 422);
        }

        return mb_substr($f, 0, 240);
    }

    private function folder(Device $d): string
    {
        $f = (string) $d->setting('folder', '');

        return rtrim($f === '' ? self::defaultFolder() : $f, '/\\');
    }

    /** @return array{ok: bool, message: string} */
    private function folderOk(Device $d): array
    {
        $dir = $this->folder($d);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return ['ok' => false, 'message' => "The folder $dir cannot be created."];
        }

        return is_writable($dir) ? ['ok' => true, 'message' => "Receipts are saved as text files in $dir."] : ['ok' => false, 'message' => "The folder $dir cannot be written to."];
    }

    /** Saves a printout as a text file in the virtual printer's folder. @return string the file written @throws DeviceException */
    public function writeText(Device $device, string $text, string $kind, ?int $orderId = null): string
    {
        $r = $this->folderOk($device);
        if (! $r['ok']) {
            $device->forceFill(['status' => 'offline', 'status_message' => mb_substr($r['message'], 0, 250), 'last_checked_at' => now()])->save();
            throw new DeviceException($r['message']);
        }
        $name = now()->format('Ymd-His').'-'.preg_replace('/[^a-z_]/', '', $kind).($orderId ? '-'.$orderId : '').'-'.bin2hex(random_bytes(2)).'.txt';
        $path = $this->folder($device).DIRECTORY_SEPARATOR.$name;
        if (@file_put_contents($path, $text) === false) {
            throw new DeviceException("Could not write $path.");
        }
        $device->forceFill(['status' => 'online', 'status_message' => null, 'last_seen_at' => now(), 'last_checked_at' => now()])->save();

        return $path;
    }

    /** What can open the drawer by itself: a cash sale, a cash refund, cash put in or taken out, and "no sale". */
    public const DRAWER_EVENTS = ['sale', 'refund', 'movement', 'no_sale'];

    /** Does this drawer open for this event? A cashier or manager pressing "open drawer" ($event = 'manual') always gets it. */
    public function drawerOpensOn(Device $d, string $event): bool
    {
        if ($event === 'manual') {
            return true;
        }
        $on = $d->setting('drawer_open_on');

        return in_array($event, is_array($on) ? $on : self::DRAWER_EVENTS, true);
    }

    /**
     * Opens the drawer through its printer (or the drawer's own address). $event says why: sale (a cash payment closed the order), refund, movement,
     * no_sale or manual. A drawer set not to open for that event is left shut and the answer says so.
     *
     * @return array{ok: bool, message: string}
     */
    public function openDrawer(?int $actor = null, ?int $orderId = null, string $event = 'manual'): array
    {
        $d = $this->forRole('cash_drawer');
        if (! $d) {
            return ['ok' => false, 'message' => 'No cash drawer is assigned.'];
        }
        if (! $this->drawerOpensOn($d, $event)) {
            return ['ok' => true, 'message' => 'This drawer is set not to open for that.', 'skipped' => true];
        }
        try {
            $this->send($d, EscPos::drawerKick((int) $d->setting('drawer_pin', 0), (string) $d->setting('drawer_command', 'escp'), (int) $d->setting('drawer_pulse', 120)));
            $r = ['ok' => true, 'message' => 'The drawer was told to open.'];
        } catch (DeviceException $e) {
            $r = ['ok' => false, 'message' => $e->getMessage()];
        }
        AuditLogger::log(AuditEvents::DEVICE_DRAWER_OPENED, $orderId, ['device_id' => $d->id, 'ok' => $r['ok'], 'event' => $event], null, $actor, ['entity_type' => 'device', 'entity_id' => $d->id]);

        return $r;
    }

    /**
     * Printers installed on the POS machine that are not in the registry yet, for the "Add printer" and role dropdowns.
     *
     * @return array{available: bool, windows: bool, queues: list<string>}
     */
    public function systemPrinters(): array
    {
        $taken = Device::where('driver', 'cups')->get()->map(fn (Device $d) => (string) $d->setting('queue'))->all();
        $all = $this->cups->queues();

        return ['available' => $all !== [] || $this->cups->available(), 'windows' => CupsSpooler::windows(), 'queues' => array_values(array_diff($all, $taken))];
    }

    // ------------------------------------------------------------------ discovery and monitoring

    /**
     * Looks for network printers by trying the standard ports on a bounded range. Never more than discover_max_hosts
     * addresses, and only private ranges. @param string $cidr for example 192.168.1.0/24 @return list<array{host: string, port: int, registered: bool}>
     */
    public function discover(string $cidr): array
    {
        if (! preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $cidr, $m) || ! filter_var($m[1], FILTER_VALIDATE_IP)) {
            throw new ApiException('Use a range like 192.168.1.0/24.', 'VALIDATION_FAILED', 422);
        }
        $bits = (int) $m[2];
        $hosts = 2 ** (32 - $bits);
        if ($bits < 24 || $bits > 32 || $hosts > (int) config('pos.devices.discover_max_hosts', 256)) {
            throw new ApiException('Scan at most 256 addresses at a time (a /24 or smaller).', 'VALIDATION_FAILED', 422);
        }
        if (! $this->isPrivate($m[1])) {
            throw new ApiException('Only private network ranges can be scanned.', 'VALIDATION_FAILED', 422);
        }
        $base = ip2long($m[1]) & (-1 << (32 - $bits));
        $known = Device::whereNotNull('host')->get()->map(fn ($d) => $d->host.':'.$d->port)->all();
        $found = [];
        for ($i = 0; $i < $hosts; $i++) {
            $ip = long2ip($base + $i);
            foreach ((array) config('pos.devices.discover_ports', [9100]) as $port) {
                if ($this->transport->probe($ip, (int) $port, 0.25)) {
                    $found[] = ['host' => $ip, 'port' => (int) $port, 'registered' => in_array($ip.':'.$port, $known, true)];
                }
            }
        }

        return $found;
    }

    private function isPrivate(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false;
    }

    /** A device (or an agent on its behalf) reports in. Authenticated by the device's own token. */
    public function heartbeat(string $token, ?string $status = null, ?string $message = null): ?Device
    {
        if (strlen($token) < 20) {
            return null;
        }
        $d = Device::where('heartbeat_token', $token)->first();
        if (! $d) {
            return null;
        }
        $ok = ! in_array($status, ['error', 'offline'], true);
        $d->forceFill(['status' => $ok ? 'online' : (string) $status, 'status_message' => $ok ? null : mb_substr((string) $message, 0, 250),
            'last_seen_at' => now(), 'last_checked_at' => now()])->save();

        return $d;
    }

    /** A device that reports in by heartbeat and has gone quiet reads as offline; printers are judged by their last send instead. */
    public function effectiveStatus(Device $d): string
    {
        if ($d->status === 'online' && $d->last_seen_at && $d->last_seen_at->lt(now()->subSeconds((int) config('pos.devices.offline_after_seconds', 180))) && ! $d->host) {
            return 'offline';
        }

        return $d->enabled ? (string) ($d->status ?: "offline") : 'disabled';
    }

    /** @return array<string, mixed> */
    public function describe(Device $d): array
    {
        $roles = DeviceAssignment::where('device_id', $d->id)->pluck('role')->all();

        return ['id' => $d->id, 'name' => $d->name, 'type' => $d->type, 'type_label' => Device::TYPES[$d->type] ?? $d->type, 'driver' => $d->driver,
            'host' => $d->host, 'port' => $d->port, 'queue' => $d->setting('queue'), 'serial' => $d->serial, 'settings' => $d->settings ?? [], 'enabled' => $d->enabled,
            'status' => $this->effectiveStatus($d), 'status_message' => $d->status_message, 'last_seen_at' => $d->last_seen_at?->toIso8601String(),
            'roles' => $roles, 'can_test' => in_array($d->driver, ['escpos-network', 'tcp', 'cups', 'file'], true), 'can_identify' => $d->type === 'printer'];
    }
}

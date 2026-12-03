<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\FiscalReceipt;
use App\Models\Plugin;
use App\Models\PrintJob;
use App\Models\Staff;
use App\Models\StaffDeviceId;
use App\Services\AuditLogger;
use App\Services\Devices\DeviceService;
use App\Services\Devices\PrintService;
use App\Services\Fiscal\FiscalService;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The Tools screen. Every route here needs DEVICE_MANAGE. */
class ToolsController extends Controller
{
    public function __construct(private readonly DeviceService $devices, private readonly PrintService $printing, private readonly FiscalService $fiscal) {}

    /** Sync status for the Tools card (and the same facts the Back Office shows for this till). */
    public function syncStatus(\App\Services\Sync\SyncService $sync): JsonResponse
    {
        return response()->json(['ok' => true, 'install' => \App\Services\Hub\Install::status(), 'sync' => $sync->status()]);
    }

    /** "Why is it not syncing?": says in plain words whether the till can reach the Back Office and whether it accepts this till. */
    public function syncTest(): JsonResponse
    {
        return response()->json(['ok' => true, 'test' => \App\Services\Hub\Install::diagnose()]);
    }

    /** Force sync: pull everything and send everything now, instead of waiting for the next minute. */
    public function syncForce(\App\Services\Sync\SyncService $sync): JsonResponse
    {
        $r = $sync->run(true, true, true);
        AuditLogger::log(AuditEvents::SYNC_FORCED, null, ['action' => 'force_sync', 'pull' => $r['pull']['ok'], 'push' => $r['push']['ok']]);

        return response()->json(['ok' => $r['pull']['ok'] && $r['push']['ok'], 'result' => $r, 'install' => \App\Services\Hub\Install::status(), 'sync' => $sync->status()]);
    }

    public function overview(): JsonResponse
    {
        $roles = [];
        $assigned = DeviceAssignment::pluck('device_id', 'role');
        foreach (config('pos.devices.roles', []) as $role => $r) {
            $roles[] = ['role' => $role, 'label' => $r['label'], 'types' => $r['types'], 'device_id' => $assigned[$role] ?? null];
        }
        $jobs = PrintJob::whereIn('kind', array_keys(PrintService::ROLE_FOR_KIND))->whereIn('status', ['pending', 'failed'])->orderByDesc('id')->limit(50)->get();
        $counts = PrintJob::whereIn('kind', array_keys(PrintService::ROLE_FOR_KIND))->where('created_at', '>=', now()->subDay())
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'ok' => true,
            'devices' => Device::orderBy('name')->get()->map(fn (Device $d) => $this->devices->describe($d))->all(),
            'system_printers' => $this->devices->systemPrinters(),
            'types' => collect(Device::TYPES)->map(fn ($label, $key) => ['type' => $key, 'label' => $label])->values()->all(),
            'roles' => $roles,
            'routing' => $this->routing(),
            'print' => [
                'last_24h' => ['printed' => (int) ($counts['printed'] ?? 0), 'waiting' => (int) ($counts['pending'] ?? 0), 'failed' => (int) ($counts['failed'] ?? 0)],
                'jobs' => $jobs->map(fn (PrintJob $j) => [
                    'id' => $j->id, 'kind' => $j->kind, 'order_id' => $j->order_id, 'status' => $j->status, 'attempts' => $j->attempts, 'last_error' => $j->last_error,
                    'created_at' => $j->created_at?->toIso8601String(), 'next_attempt_at' => $j->next_attempt_at?->toIso8601String(),
                ])->all(),
            ],
            'fiscal' => [
                'plugin' => $this->fiscal->activePlugin()?->name, 'summary' => $this->fiscal->summary(),
                'items' => FiscalReceipt::whereIn('status', ['pending', 'failed', 'rejected'])->orderByDesc('id')->limit(30)->get()
                    ->map(fn (FiscalReceipt $f) => ['id' => $f->id, 'order_id' => $f->order_id, 'kind' => $f->kind ?: 'sale', 'status' => $f->status, 'attempts' => $f->attempts, 'last_error' => $f->last_error])->all(),
            ],
            'plugins' => Plugin::orderBy('name')->get()->map(fn (Plugin $p) => ['id' => $p->id, 'name' => $p->name, 'type' => $p->type, 'enabled' => $p->enabled,
                'health' => $p->health, 'health_message' => $p->health_message, 'health_checked_at' => $p->health_checked_at?->toIso8601String()])->all(),
        ]);
    }

    // ------------------------------------------------------------------ devices

    public function save(Request $request, ?Device $device = null): JsonResponse
    {
        $in = $request->validate([
            'name' => ['required', 'string', 'max:80'], 'type' => ['required', 'string'], 'driver' => ['nullable', 'string', 'in:escpos-network,tcp,cups,file,generic'], 'host' => ['nullable', 'string', 'max:120'],
            'port' => ['nullable', 'integer'], 'serial' => ['nullable', 'string', 'max:80'], 'enabled' => ['nullable', 'boolean'], 'settings' => ['nullable', 'array'],
        ]);
        if (! empty($in['serial']) && Device::where('serial', $in['serial'])->when($device, fn ($q) => $q->where('id', '!=', $device->id))->exists()) {
            throw new ApiException('Another device already has that serial number.', 'DUPLICATE', 409);
        }
        $d = $this->devices->save($in, $device, $request->user()->id);

        return response()->json(['ok' => true, 'device' => $this->devices->describe($d)]);
    }

    public function destroy(Request $request, Device $device): JsonResponse
    {
        $this->devices->remove($device, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    public function test(Request $request, Device $device): JsonResponse
    {
        $r = $this->devices->test($device, $request->user()->id);

        return response()->json(['ok' => true, 'test' => $r, 'device' => $this->devices->describe($device->refresh())]);
    }

    public function identify(Request $request, Device $device): JsonResponse
    {
        $r = $this->devices->identify($device, $request->user()->id);

        return response()->json(['ok' => true, 'identify' => $r, 'device' => $this->devices->describe($device->refresh())]);
    }

    public function printers(): JsonResponse
    {
        return response()->json(['ok' => true] + ['system_printers' => $this->devices->systemPrinters()]);
    }

    public function discover(Request $request): JsonResponse
    {
        $in = $request->validate(['range' => ['required', 'string', 'max:20']]);

        return response()->json(['ok' => true, 'found' => $this->devices->discover($in['range'])]);
    }

    public function assign(Request $request, string $role): JsonResponse
    {
        $in = $request->validate(['device_id' => ['nullable', 'integer']]);
        $device = ! empty($in['device_id']) ? (Device::find($in['device_id']) ?? throw new ApiException('That device does not exist.', 'NOT_FOUND', 404)) : null;
        $this->devices->assign($role, $device, $request->user()->id);

        return response()->json(['ok' => true]);
    }

    /**
     * Production places and what prints for each: main printer, duplicates, backup. 'kitchen' covers items with no place; 'receipt' covers receipts and bills.
     *
     * @return array<string, mixed>
     */
    private function routing(): array
    {
        $places = \App\Models\Catalog\ProductionPlace::where('is_active', true)->orderBy('name')->get();
        $row = fn (string $target, string $label, bool $mainIsRole) => ['target' => $target, 'label' => $label, 'main_is_role' => $mainIsRole] + \App\Services\Devices\PrinterRouting::describe($target);

        return [
            'places' => $places->map(fn ($p) => $row('place:'.$p->id, $p->name, false) + ['kds_station' => (bool) $p->kds_station])->values()->all(),
            'kitchen' => $row('kitchen', 'Default kitchen printer (items with no production place)', true),
            'receipt' => $row('receipt', 'Receipt printer (receipts, bills, tax receipts)', true),
        ];
    }

    public function saveRouting(Request $request): JsonResponse
    {
        $in = $request->validate(['target' => ['required', 'string', 'regex:/^(kitchen|receipt|place:\d+)$/'], 'primary' => ['nullable', 'integer'], 'duplicates' => ['nullable', 'array', 'max:5'], 'duplicates.*' => ['integer'], 'backup' => ['nullable', 'integer']]);
        if (str_starts_with($in['target'], 'place:') && ! \App\Models\Catalog\ProductionPlace::find((int) substr($in['target'], 6))) {
            throw new ApiException('That production place does not exist.', 'NOT_FOUND', 404);
        }
        $ids = array_values(array_filter(array_merge([$in['primary'] ?? null, $in['backup'] ?? null], $in['duplicates'] ?? [])));
        $printers = Device::where('type', 'printer')->whereIn('id', $ids)->pluck('id')->all();
        foreach ($ids as $id) {
            in_array($id, $printers, true) || throw new ApiException('Choose printers that have been added under Devices.', 'VALIDATION_FAILED', 422);
        }
        \App\Services\Devices\PrinterRouting::save($in['target'], $in['primary'] ?? null, $in['duplicates'] ?? [], $in['backup'] ?? null);
        AuditLogger::log(AuditEvents::DEVICE_ASSIGNED, null, ['routing' => $in['target'], 'primary' => $in['primary'] ?? null, 'duplicates' => $in['duplicates'] ?? [], 'backup' => $in['backup'] ?? null], null, $request->user()->id);

        return response()->json(['ok' => true, 'routing' => $this->routing()]);
    }

    /** Readiness of the hardware from what it last proved. */
    public function hardware(\App\Services\Devices\Hardware $hw): JsonResponse
    {
        return response()->json(['ok' => true] + $hw->report());
    }

    /** Tests every assigned device now; slips=true also prints a test slip on each printer. */
    public function hardwareCheck(Request $request, \App\Services\Devices\Hardware $hw): JsonResponse
    {
        $in = $request->validate(['slips' => ['nullable', 'boolean']]);

        return response()->json(['ok' => true] + $hw->report(true, (bool) ($in['slips'] ?? false), $request->user()->id));
    }

    /** The order screen calls this when a scan was read (any signed-in employee): proof the scanner works. */
    public function scannerSeen(): JsonResponse
    {
        \App\Services\Devices\Hardware::noteSeen('scanner');

        return response()->json(['ok' => true]);
    }

    public function openDrawer(Request $request): JsonResponse
    {
        return response()->json(['ok' => true, 'drawer' => $this->devices->openDrawer($request->user()->id)]);
    }

    // ------------------------------------------------------------------ print jobs and fiscal queue

    public function retryPrint(Request $request, PrintJob $job): JsonResponse
    {
        if (! isset(PrintService::ROLE_FOR_KIND[$job->kind])) {
            throw new ApiException('That job is not printed by a device.', 'BAD_REQUEST', 422);
        }

        return response()->json(['ok' => true, 'result' => $this->printing->retry($job, $request->user()->id)]);
    }

    public function retryFiscal(Request $request, FiscalReceipt $receipt): JsonResponse
    {
        return response()->json(['ok' => true, 'result' => $this->fiscal->retry($receipt, $request->user()->id)]);
    }

    // ------------------------------------------------------------------ reader enrolments

    public function staffIds(): JsonResponse
    {
        $map = StaffDeviceId::pluck('device_pin', 'staff_id');

        return response()->json(['ok' => true, 'staff' => Staff::where('is_active', true)->orderBy('name')->get(['id', 'name', 'role'])
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'role' => $s->role, 'device_pin' => $map[$s->id] ?? null])->all()]);
    }

    public function setStaffId(Request $request, Staff $staff): JsonResponse
    {
        $in = $request->validate(['device_pin' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9]*$/']]);
        $pin = trim((string) ($in['device_pin'] ?? ''));
        if ($pin === '') {
            StaffDeviceId::where('staff_id', $staff->id)->delete();
        } else {
            if (StaffDeviceId::where('device_pin', $pin)->where('staff_id', '!=', $staff->id)->exists()) {
                throw new ApiException('That reader number already belongs to someone else.', 'DUPLICATE', 409);
            }
            StaffDeviceId::updateOrCreate(['staff_id' => $staff->id], ['device_pin' => $pin]);
        }
        AuditLogger::log(AuditEvents::STAFF_DEVICE_ID_SET, null, ['staff_id' => $staff->id, 'set' => $pin !== ''], null, $request->user()->id, ['entity_type' => 'staff', 'entity_id' => $staff->id]);

        return response()->json(['ok' => true]);
    }
}

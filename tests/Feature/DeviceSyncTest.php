<?php

namespace Tests\Feature;

use App\Models\Catalog\ProductionPlace;
use App\Models\Device;
use App\Models\DeviceAssignment;
use App\Models\PrinterRoute;
use App\Services\Devices\DeviceService;
use App\Services\Devices\PrinterRouting;
use App\Services\Sync\ConfigApplier;
use Illuminate\Support\Facades\DB;

/** Written but never executed in the build environment: devices and printer routing travel both ways without bouncing. */
class DeviceSyncTest extends PosApiTestCase
{
    private function connect(): void
    {
        config(['pos.sync.url' => 'https://bo.test', 'pos.sync.token' => 'bo_secret', 'pos.sync.terminal' => 'T1']);
    }

    private function events(string $type): array
    {
        return DB::table('sync_outbox')->where('type', $type)->orderBy('id')->get()->map(fn ($r) => json_decode($r->payload, true))->all();
    }

    private function package(array $extra = []): array
    {
        $dev = fn ($code, $name, $data, $active = true) => ['code' => $code, 'name' => $name, 'is_active' => $active, 'data' => $data];

        return ['entities' => array_merge([
            'production_place' => [['code' => 'BAR', 'name' => 'Bar', 'is_active' => true, 'data' => ['type' => 'bar']]],
            'device' => [
                $dev('DEV-0001', 'Receipt printer', ['type' => 'printer', 'driver' => 'escpos-network', 'host' => '192.168.1.50', 'port' => 9100, 'roles' => ['receipt_printer'], 'paper_chars' => 48]),
                $dev('DEV-0002', 'Bar printer', ['type' => 'printer', 'driver' => 'escpos-network', 'host' => '192.168.1.51']),
                $dev('DEV-0003', 'Bar copy', ['type' => 'printer', 'driver' => 'escpos-network', 'host' => '192.168.1.52']),
                $dev('DEV-0004', 'Other till drawer', ['type' => 'cash_drawer', 'driver' => 'generic', 'terminal' => 'T9']),
            ],
            'place_setup' => [['code' => 'PPS-1-BAR', 'name' => 'Bar', 'is_active' => true, 'data' => ['target' => 'place', 'place' => 'BAR', 'printer' => 'DEV-0002', 'printer_duplicates' => ['DEV-0003']]]],
        ], $extra)];
    }

    public function test_devices_and_routing_from_the_back_office_are_applied_and_not_announced_back(): void
    {
        $this->connect();
        app(ConfigApplier::class)->apply($this->package());
        $rc = Device::where('external_code', 'DEV-0001')->firstOrFail();
        $this->assertSame(['192.168.1.50', 9100, 48], [$rc->host, $rc->port, $rc->settings['paper_chars']]);
        $this->assertSame($rc->id, (int) DeviceAssignment::where('role', 'receipt_printer')->value('device_id'));
        $this->assertNull(Device::where('external_code', 'DEV-0004')->first(), 'a device plugged into another till is not made here');
        $bar = ProductionPlace::where('external_code', 'BAR')->firstOrFail();
        $routes = PrinterRoute::where('target', 'place:'.$bar->id)->get();
        $this->assertSame(Device::where('external_code', 'DEV-0002')->value('id'), (int) $routes->firstWhere('mode', 'primary')->device_id);
        $this->assertSame(Device::where('external_code', 'DEV-0003')->value('id'), (int) $routes->firstWhere('mode', 'duplicate')->device_id);
        $this->assertSame([], $this->events('device.upserted'));
        $this->assertSame([], $this->events('route.saved'));
    }

    public function test_a_device_retired_in_the_back_office_is_removed_here_and_a_job_it_lost_is_taken_off(): void
    {
        $this->connect();
        app(ConfigApplier::class)->apply($this->package());
        $pkg = $this->package();
        $pkg['entities']['device'][0]['data']['roles'] = [];
        $pkg['entities']['device'][2]['is_active'] = false;
        $pkg['entities']['place_setup'][0]['data']['printer_duplicates'] = [];
        app(ConfigApplier::class)->apply($pkg);
        $this->assertSame(0, DeviceAssignment::where('role', 'receipt_printer')->count());
        $this->assertNull(Device::where('external_code', 'DEV-0003')->first());
        $this->assertSame(1, PrinterRoute::count());
    }

    public function test_a_device_made_on_the_till_is_announced_with_a_code_and_its_jobs(): void
    {
        $this->connect();
        $d = app(DeviceService::class)->save(['name' => 'Bar printer', 'type' => 'printer', 'driver' => 'escpos-network', 'host' => '192.168.1.60', 'port' => 9100]);
        app(DeviceService::class)->assign('receipt_printer', $d);
        $e = $this->events('device.upserted');
        $this->assertNotEmpty($e);
        $this->assertStringStartsWith('DEV-', $e[0]['code']);
        $this->assertNull($e[0]['terminal'], 'a network printer is reached by every till of the site');
        $this->assertSame(['receipt_printer'], end($e)['roles']);
    }

    public function test_a_printer_plugged_into_this_till_belongs_to_this_till(): void
    {
        $this->connect();
        $d = app(DeviceService::class)->save(['name' => 'Drawer', 'type' => 'cash_drawer', 'driver' => 'generic']);
        $this->assertSame('T1', $d->terminal_code);
    }

    public function test_removing_a_device_and_saving_a_routing_are_announced(): void
    {
        $this->connect();
        app(ConfigApplier::class)->apply($this->package());
        $bar = ProductionPlace::where('external_code', 'BAR')->firstOrFail();
        $a = Device::where('external_code', 'DEV-0002')->firstOrFail();
        $b = Device::where('external_code', 'DEV-0003')->firstOrFail();
        PrinterRouting::save('place:'.$bar->id, $a->id, [], $b->id);
        $r = $this->events('route.saved');
        $this->assertSame(['place', 'BAR', 'DEV-0002', [], 'DEV-0003'], [$r[0]['target'], $r[0]['place'], $r[0]['printer'], $r[0]['duplicates'], $r[0]['backup']]);
        app(DeviceService::class)->remove($b);
        $this->assertSame([['code' => 'DEV-0003']], $this->events('device.removed'));
    }

    public function test_a_status_change_is_reported_for_a_device_the_back_office_knows(): void
    {
        $this->connect();
        app(ConfigApplier::class)->apply($this->package());
        $d = Device::where('external_code', 'DEV-0002')->firstOrFail();
        $d->forceFill(['status' => 'offline', 'status_message' => 'No answer'])->save();
        $s = $this->events('device.status');
        $this->assertSame(['DEV-0002', 'offline'], [$s[0]['code'], $s[0]['status']]);
    }
    public function test_a_test_print_asked_for_in_the_back_office_is_run_and_reported_back(): void
    {
        $this->connect();
        $d = Device::create(['name' => 'Bar printer', 'type' => 'printer', 'driver' => 'file', 'settings' => ['path' => sys_get_temp_dir().'/pos-test-print'], 'enabled' => true, 'external_code' => 'DEV-0002']);
        \Illuminate\Support\Facades\Http::fake([
            'bo.test/api/v1/sync/commands*' => \Illuminate\Support\Facades\Http::response(['ok' => true, 'commands' => [['id' => 7, 'device' => 'DEV-0002', 'command' => 'test'], ['id' => 8, 'device' => 'NOPE', 'command' => 'test']]]),
            'bo.test/api/v1/sync/commands/*' => \Illuminate\Support\Facades\Http::response(['ok' => true]),
        ]);
        $n = app(\App\Services\Sync\SyncService::class)->runCommands();
        $this->assertSame(2, $n);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/commands/8/result') && $r['ok'] === false);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/commands/7/result'));
        $this->assertNotNull($d->fresh()->last_checked_at);
    }
}

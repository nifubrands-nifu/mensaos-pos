<?php

namespace Tests\Feature;

use App\Models\Catalog\Item;
use App\Models\Device;
use App\Models\FiscalReceipt;
use App\Models\Order;
use App\Models\Plugin;
use App\Models\PrintJob;
use App\Models\StaffDeviceId;
use App\Plugins\PluginManager;
use App\Services\Attendance\AttendanceService;
use App\Services\Devices\DeviceException;
use App\Services\Devices\PrintService;
use App\Services\Devices\Transport;
use App\Services\Fiscal\FiscalService;
use Illuminate\Support\Facades\Cache;
use Plugins\FakeFiscal\FakeFiscal;

class FakeTransport implements Transport
{
    /** @var list<array{host: string, port: int, bytes: string}> */
    public array $sent = [];

    /** @var list<string> hosts that refuse connections */
    public array $down = [];

    /** @var list<string> hosts that answer a probe */
    public array $alive = [];

    public function send(string $host, int $port, string $bytes, float $timeout): void
    {
        if (in_array($host, $this->down, true)) {
            throw new DeviceException("Could not connect to {$host}:{$port} (refused).");
        }
        $this->sent[] = ['host' => $host, 'port' => $port, 'bytes' => $bytes];
    }

    public function probe(string $host, int $port, float $timeout): bool
    {
        return ! in_array($host, $this->down, true) && (in_array($host, $this->alive, true) || $this->alive === []);
    }
}

/** Phase 10: the device registry, real (retryable) printing, the fiscal ledger and the ZKTeco feed. No hardware is touched. */
class ToolsDevicesTest extends PosApiTestCase
{
    private FakeTransport $net;

    protected function setUp(): void
    {
        parent::setUp();
        $this->net = new FakeTransport;
        $this->app->instance(Transport::class, $this->net);
    }

    private function h_post(string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->postJson($url, $body);
    }

    private function h_put(string $url, array $body = [], string $as = 'Kerry')
    {
        return $this->signIn($as)->withHeaders(['Idempotency-Key' => uniqid('k', true)])->putJson($url, $body);
    }

    private function printer(string $name, string $host, ?string $role = null): Device
    {
        $id = $this->h_post('/api/tools/devices', ['name' => $name, 'type' => 'printer', 'host' => $host, 'port' => 9100])->assertOk()->json('device.id');
        $role && $this->h_put("/api/tools/roles/$role", ['device_id' => $id])->assertOk();

        return Device::findOrFail($id);
    }

    private function sentOrder(string $as = 'Kerry'): int
    {
        $o = $this->signIn($as)->postJson('/api/tabs/create', ['tab_name' => $this->tabName(), 'guest_count' => 1])->assertOk()->json('order_id');
        $id = Item::where('sku', 'lemon-cake')->firstOrFail()->id;
        $this->signIn($as)->postJson("/api/orders/$o/items", ['item_id' => $id, 'revision' => Order::findOrFail($o)->revision])->assertOk();
        $this->signIn($as)->postJson("/api/orders/$o/fire", ['revision' => Order::findOrFail($o)->revision])->assertOk();

        return $o;
    }

    private function payCash(int $o): void
    {
        $this->h_post("/api/orders/$o/payments", ['plugin_id' => 'cash', 'fields' => ['tendered' => 10]])->assertStatus(201);
    }

    // ------------------------------------------------------------ registry

    public function test_only_device_managers_can_use_tools(): void
    {
        $this->signIn('James')->getJson('/api/tools')->assertStatus(403);
        $this->signIn('Kerry')->getJson('/api/tools')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_a_role_only_accepts_a_matching_device_type(): void
    {
        $scanner = $this->h_post('/api/tools/devices', ['name' => 'Scanner', 'type' => 'scanner'])->assertOk()->json('device.id');
        $this->h_put('/api/tools/roles/kitchen_printer', ['device_id' => $scanner])->assertStatus(422);
        $p = $this->printer('Kitchen', '10.0.0.5');
        $this->h_put('/api/tools/roles/kitchen_printer', ['device_id' => $p->id])->assertOk();
        $this->assertContains('kitchen_printer', $this->signIn('Kerry')->getJson('/api/tools')->json('devices.0.roles'));
        $this->assertDatabaseHas('audit_log', ['event_type' => 'device_assigned']);
    }

    public function test_test_and_identify_report_what_the_device_really_did(): void
    {
        $p = $this->printer('Bar', '10.0.0.6');
        $this->h_post("/api/tools/devices/{$p->id}/test")->assertOk()->assertJsonPath('test.ok', true)->assertJsonPath('device.status', 'online');

        $this->h_post("/api/tools/devices/{$p->id}/identify")->assertOk()->assertJsonPath('identify.ok', true);
        $this->assertStringContainsString('TEST', $this->net->sent[0]['bytes']);

        $this->net->down[] = '10.0.0.6';
        $this->h_post("/api/tools/devices/{$p->id}/test")->assertOk()->assertJsonPath('test.ok', false)->assertJsonPath('device.status', 'offline');
        $this->h_post("/api/tools/devices/{$p->id}/identify")->assertOk()->assertJsonPath('identify.ok', false);
    }

    public function test_discovery_is_bounded_and_private_only(): void
    {
        $this->h_post('/api/tools/discover', ['range' => '192.168.0.0/16'])->assertStatus(422);
        $this->h_post('/api/tools/discover', ['range' => '8.8.8.0/24'])->assertStatus(422);
        $this->net->alive = ['192.168.1.20'];
        $found = $this->h_post('/api/tools/discover', ['range' => '192.168.1.0/24'])->assertOk()->json('found');
        $this->assertSame([['host' => '192.168.1.20', 'port' => 9100, 'registered' => false]], $found);
    }

    public function test_a_heartbeat_marks_a_device_online_and_a_wrong_token_is_refused(): void
    {
        $id = $this->h_post('/api/tools/devices', ['name' => 'Scale', 'type' => 'scale'])->assertOk()->json('device.id');
        $token = Device::withoutGlobalScopes()->findOrFail($id)->makeVisible('heartbeat_token')->heartbeat_token;
        $this->postJson('/api/devices/heartbeat', ['token' => $token])->assertOk();
        $this->assertSame('online', Device::find($id)->status);
        $this->postJson('/api/devices/heartbeat', ['token' => str_repeat('x', 40)])->assertStatus(403);
    }

    public function test_removing_a_device_only_unassigns_it(): void
    {
        $p = $this->printer('Kitchen', '10.0.0.5', 'kitchen_printer');
        $this->signIn('Kerry')->withHeaders(['Idempotency-Key' => uniqid('k', true)])->deleteJson("/api/tools/devices/{$p->id}")->assertOk();
        $o = $this->sentOrder();   // sending still works with the printer gone
        $this->assertSame('pending', PrintJob::where('order_id', $o)->value('status'));
        $this->assertStringContainsString('No kitchen printer', (string) PrintJob::where('order_id', $o)->value('last_error'));
    }

    // ------------------------------------------------------------ printing

    public function test_sending_an_order_prints_on_the_kitchen_printer_and_only_then_says_printed(): void
    {
        $p = $this->printer('Kitchen', '10.0.0.5', 'kitchen_printer');
        $o = $this->sentOrder();
        $job = PrintJob::where('order_id', $o)->where('kind', 'kitchen')->firstOrFail();
        $this->assertSame('printed', $job->status);
        $this->assertSame($p->id, $job->device_id);
        $this->assertNotNull($job->printed_at);
        $this->assertCount(1, $this->net->sent);
        $this->assertStringContainsString('Lemon Cake', $this->net->sent[0]['bytes']);
        $this->assertStringContainsString('KITCHEN', $this->net->sent[0]['bytes']);
    }

    public function test_a_printer_that_is_down_never_shows_printed_and_the_job_is_retried_later(): void
    {
        $this->printer('Kitchen', '10.0.0.5', 'kitchen_printer');
        $this->net->down[] = '10.0.0.5';
        $o = $this->sentOrder();   // the order is sent regardless
        $job = PrintJob::where('order_id', $o)->firstOrFail();
        $this->assertSame('pending', $job->status);
        $this->assertSame(1, $job->attempts);
        $this->assertNull($job->printed_at);
        $this->assertStringContainsString('refused', $job->last_error);
        $this->assertCount(0, $this->net->sent);

        // Not due yet: the worker leaves it alone.
        $this->assertSame(0, app(PrintService::class)->work()['tried']);

        // The printer comes back; the job becomes due; the worker prints it exactly once.
        $this->net->down = [];
        PrintJob::whereKey($job->id)->update(['next_attempt_at' => now()->subSecond()]);
        $this->assertSame(1, app(PrintService::class)->work()['printed']);
        $this->assertSame('printed', $job->refresh()->status);
        $this->assertSame(0, app(PrintService::class)->work()['tried']);
        $this->assertCount(1, $this->net->sent);
    }

    public function test_after_the_last_attempt_the_job_is_failed_and_a_manager_can_retry_it(): void
    {
        $this->printer('Kitchen', '10.0.0.5', 'kitchen_printer');
        $this->net->down[] = '10.0.0.5';
        $o = $this->sentOrder();
        $job = PrintJob::where('order_id', $o)->firstOrFail();
        for ($i = 0; $i < 10; $i++) {
            PrintJob::whereKey($job->id)->where('status', 'pending')->update(['next_attempt_at' => now()->subSecond()]);
            app(PrintService::class)->work();
        }
        $this->assertSame('failed', $job->refresh()->status);
        $this->assertSame(6, $job->attempts);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'print_job_failed']);
        $this->assertSame(1, $this->signIn('Kerry')->getJson('/api/tools')->json('print.last_24h.failed'));

        $this->h_post("/api/tools/print-jobs/{$job->id}/retry")->assertOk()->assertJsonPath('result.ok', false);
        $this->net->down = [];
        $this->h_post("/api/tools/print-jobs/{$job->id}/retry")->assertOk()->assertJsonPath('result.ok', true);
        $this->assertSame('printed', $job->refresh()->status);
    }

    public function test_a_stale_kitchen_ticket_is_not_printed_late_automatically(): void
    {
        $o = $this->sentOrder();   // no printer yet
        $job = PrintJob::where('order_id', $o)->firstOrFail();
        $this->printer('Kitchen', '10.0.0.5', 'kitchen_printer');
        PrintJob::whereKey($job->id)->update(['created_at' => now()->subHour(), 'next_attempt_at' => null]);
        app(PrintService::class)->work();
        $this->assertSame('failed', $job->refresh()->status);
        $this->assertCount(0, $this->net->sent);
    }

    public function test_a_cash_sale_prints_a_receipt_and_opens_the_drawer(): void
    {
        $this->printer('Front', '10.0.0.7', 'receipt_printer');
        $drawer = $this->printer('Drawer', '10.0.0.8', 'cash_drawer');
        $o = $this->sentOrder();
        $this->payCash($o);

        $receipt = PrintJob::where('order_id', $o)->where('kind', 'receipt')->firstOrFail();
        $this->assertSame('printed', $receipt->status);
        $kick = collect($this->net->sent)->firstWhere('host', '10.0.0.8');
        $this->assertNotNull($kick);
        $this->assertStringContainsString("\x1Bp", $kick['bytes']);
        $slip = collect($this->net->sent)->firstWhere('host', '10.0.0.7');
        $this->assertStringContainsString('Lemon Cake', $slip['bytes']);
        $this->assertStringContainsString('TOTAL', $slip['bytes']);
        $this->assertSame('online', $drawer->refresh()->status);
    }

    public function test_the_drawer_commands_and_what_opens_it_are_settings(): void
    {
        $this->assertSame("\x1Bp\x00\x3C\x78", \App\Services\Devices\EscPos::drawerKick(0, 'escp', 120));
        $this->assertSame("\x10\x14\x01\x01\x01", \App\Services\Devices\EscPos::drawerKick(1, 'dle'));
        $this->assertStringContainsString("\x1Bp\x01", \App\Services\Devices\EscPos::drawerKick(0, 'escp_both'));

        $drawer = $this->printer('Drawer', '10.0.0.8', 'cash_drawer');
        $this->h_put("/api/tools/devices/{$drawer->id}", ['settings' => ['drawer_command' => 'dle', 'drawer_open_on' => ['no_sale', 'bogus']]])->assertOk();
        $this->assertSame(['no_sale'], $drawer->refresh()->settings['drawer_open_on']);
        $o = $this->sentOrder();
        $this->payCash($o);   // a cash sale, but the drawer is set to open only for no-sale
        $this->assertNull(collect($this->net->sent)->firstWhere('host', '10.0.0.8'));
        $this->h_post('/api/tools/drawer/open')->assertOk()->assertJsonPath('drawer.ok', true);   // pressing the button always opens it
        $kick = collect($this->net->sent)->firstWhere('host', '10.0.0.8');
        $this->assertStringContainsString("\x10\x14\x01", $kick['bytes']);
    }

    public function test_a_drawer_that_cannot_be_reached_says_so(): void
    {
        $this->printer('Drawer', '10.0.0.8', 'cash_drawer');
        $this->net->down[] = '10.0.0.8';
        $this->h_post('/api/tools/drawer/open')->assertOk()->assertJsonPath('drawer.ok', false);
        $o = $this->sentOrder();
        $this->payCash($o);   // the sale still completes
        $this->assertSame('closed', Order::find($o)->status);
    }

    // ------------------------------------------------------------ fiscal

    private function useFakeFiscal(): void
    {
        require_once base_path('tests/Fixtures/plugins/fake-fiscal/src/FakeFiscal.php');
        config(['pos.plugins_also' => [base_path('tests/Fixtures/plugins')]]);
        $m = app(PluginManager::class);
        $m->manifests(true);
        $row = $m->register('fake-fiscal');
        $m->setEnabled($row, true);
        FakeFiscal::$result = ['ok' => true, 'message' => 'ok', 'reference' => 'FAKE-1'];
        FakeFiscal::$seen = [];
        Cache::flush();
    }

    public function test_a_closed_sale_is_reported_and_the_ledger_records_the_reference(): void
    {
        $this->useFakeFiscal();
        $o = $this->sentOrder();
        $this->payCash($o);
        $row = FiscalReceipt::where('order_id', $o)->firstOrFail();
        $this->assertSame('submitted', $row->status);
        $this->assertSame('FAKE-1', $row->reference);
        $this->assertSame('6.00', FakeFiscal::$seen[0]['total']);
        $this->assertSame('Lemon Cake', FakeFiscal::$seen[0]['lines'][0]['name']);
    }

    public function test_a_failing_authority_never_stops_the_sale_and_the_report_retries_later(): void
    {
        $this->useFakeFiscal();
        FakeFiscal::$result = ['ok' => false, 'message' => 'Service busy', 'retry' => true];
        $o = $this->sentOrder();
        $this->payCash($o);
        $this->assertSame('closed', Order::find($o)->status);
        $row = FiscalReceipt::where('order_id', $o)->firstOrFail();
        $this->assertSame('failed', $row->status);
        $this->assertNotNull($row->next_attempt_at);
        $this->assertSame(0, app(FiscalService::class)->work()['tried']);   // not due yet

        FakeFiscal::$result = ['ok' => true, 'message' => 'ok', 'reference' => 'R2'];
        FiscalReceipt::whereKey($row->id)->update(['next_attempt_at' => now()->subSecond()]);
        $this->assertSame(1, app(FiscalService::class)->work()['submitted']);
        $this->assertSame('submitted', $row->refresh()->status);
    }

    public function test_a_rejected_receipt_stops_retrying_and_waits_for_a_person(): void
    {
        $this->useFakeFiscal();
        FakeFiscal::$result = ['ok' => false, 'message' => 'Invalid PIN', 'retry' => false];
        $o = $this->sentOrder();
        $this->payCash($o);
        $row = FiscalReceipt::where('order_id', $o)->firstOrFail();
        $this->assertSame('rejected', $row->status);
        $this->assertNull($row->next_attempt_at);
        $this->assertDatabaseHas('audit_log', ['event_type' => 'fiscal_failed']);

        FakeFiscal::$result = ['ok' => true, 'message' => 'ok', 'reference' => 'R3'];
        $this->h_post("/api/tools/fiscal/{$row->id}/retry")->assertOk()->assertJsonPath('result.ok', true);
        $this->assertSame('submitted', $row->refresh()->status);
    }

    public function test_a_crashing_fiscal_plugin_is_isolated_and_marked_unhealthy(): void
    {
        $this->useFakeFiscal();
        FakeFiscal::$result = new \RuntimeException('boom');
        $o = $this->sentOrder();
        $this->payCash($o);
        $this->assertSame('closed', Order::find($o)->status);
        $this->assertSame('error', Plugin::find('fake-fiscal')->health);
        $this->assertNotSame('submitted', FiscalReceipt::where('order_id', $o)->value('status'));
    }

    public function test_the_etims_plugin_never_claims_a_submission_it_did_not_make(): void
    {
        $m = app(PluginManager::class);
        $row = Plugin::findOrFail('etims-vscu');
        $m->configure($row, ['base_url' => 'https://etims.invalid', 'kra_pin' => 'P000000000X']);
        $m->setEnabled($row->refresh(), true);
        $o = $this->sentOrder();
        $this->payCash($o);
        $f = FiscalReceipt::where('order_id', $o)->firstOrFail();
        $this->assertSame('rejected', $f->status);
        $this->assertNull($f->reference);
        $this->assertStringContainsString('not implemented', $f->last_error);
    }

    public function test_no_fiscal_plugin_means_no_ledger_rows(): void
    {
        $o = $this->sentOrder();
        $this->payCash($o);
        $this->assertSame(0, FiscalReceipt::count());
    }

    // ------------------------------------------------------------ ZKTeco

    private function reader(): void
    {
        $m = app(PluginManager::class);
        $m->setEnabled(Plugin::findOrFail('zkteco-adms'), true);
        $this->h_post('/api/tools/devices', ['name' => 'Door reader', 'type' => 'biometric', 'serial' => 'SN123'])->assertOk();
        $this->h_put('/api/tools/staff-ids/'.$this->staff('Lily')->id, ['device_pin' => '7'])->assertOk();
    }

    public function test_a_reader_handshake_and_unknown_readers(): void
    {
        $this->reader();
        $this->get('/iclock/cdata?SN=SN123&options=all')->assertOk()->assertSee('TransFlag=TransData AttLog', false);
        $this->get('/iclock/cdata?SN=NOPE&options=all')->assertStatus(403);
        $this->get('/iclock/getrequest?SN=SN123')->assertOk()->assertSee('OK');
        $this->assertSame('online', Device::where('serial', 'SN123')->value('status'));
    }

    public function test_reader_records_become_attendance_once(): void
    {
        $this->reader();
        $lily = $this->staff('Lily');
        $svc = app(AttendanceService::class);
        $this->assertNotNull($svc->activeSession($lily->id));

        $body = "7\t2026-10-10 18:00:00\t1\t1\t0\n";
        $this->call('POST', '/iclock/cdata?SN=SN123&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body)->assertOk()->assertSee('OK: 1');
        $this->assertNull($svc->activeSession($lily->id), 'the reader clocked her out');
        $this->assertDatabaseHas('attendance_device_events', ['device_pin' => '7', 'event' => 'CLOCK_OUT', 'staff_id' => $lily->id, 'result' => 'clocked_out']);
        $this->assertSame('ZKTECO', \App\Models\AttendanceSession::where('staff_id', $lily->id)->latest('id')->value('clock_out_source'));

        // The reader re-sends the same record: nothing new happens.
        $this->call('POST', '/iclock/cdata?SN=SN123&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body)->assertOk();
        $this->assertSame(1, \App\Models\AttendanceDeviceEvent::count());
    }

    public function test_an_unmapped_reader_number_is_logged_not_guessed(): void
    {
        $this->reader();
        $this->call('POST', '/iclock/cdata?SN=SN123&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain'], "99\t2026-10-10 18:00:00\t0\t1\n")->assertOk();
        $this->assertDatabaseHas('attendance_device_events', ['device_pin' => '99', 'result' => 'unknown_user', 'staff_id' => null]);
        $this->assertSame(0, StaffDeviceId::where('device_pin', '99')->count());
    }

    public function test_pin_attendance_keeps_working_with_the_reader_plugin_off(): void
    {
        $this->reader();
        app(PluginManager::class)->setEnabled(Plugin::findOrFail('zkteco-adms'), false);
        $this->get('/iclock/cdata?SN=SN123')->assertStatus(404);

        $svc = app(AttendanceService::class);
        $svc->record($this->staff('Lily')->id, 'CLOCK_OUT');
        $this->postJson('/api/attendance/clock-in', ['pin' => '4567'])->assertOk()->assertJsonPath('status', 'clocked_in');
    }

    public function test_two_staff_cannot_share_a_reader_number(): void
    {
        $this->reader();
        $this->h_put('/api/tools/staff-ids/'.$this->staff('James')->id, ['device_pin' => '7'])->assertStatus(409);
    }

    // ------------------------------------------------------------ menu

    public function test_the_tools_button_is_live_for_managers_and_hidden_from_waiters(): void
    {
        $a = $this->signIn('Kerry')->getJson('/api/dashboard/actions')->assertOk()->json('actions');
        $this->assertSame('enabled', $a['nav.tools']['state']);
        $this->assertSame('tools', $a['nav.tools']['href']);
        $this->assertSame('hidden', $this->signIn('James')->getJson('/api/dashboard/actions')->json('actions')['nav.tools']['state']);
    }
}

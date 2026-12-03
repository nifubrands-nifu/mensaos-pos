<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Services\Devices\CupsSpooler;
use App\Services\Devices\DeviceException;
use App\Services\Devices\DeviceService;
use App\Services\Devices\Hardware;
use App\Services\Devices\Transport;
use Illuminate\Support\Facades\Process;

/** Windows printer queues, the hardware readiness report and scanner proof. No hardware is touched. */
class HardwareLayerTest extends PosApiTestCase
{
    private object $net;

    protected function setUp(): void
    {
        parent::setUp();
        $this->net = new class implements Transport
        {
            public array $sent = [];

            public array $down = [];

            public function send(string $host, int $port, string $bytes, float $timeout): void
            {
                in_array($host, $this->down, true) && throw new DeviceException("Could not connect to {$host}:{$port} (refused).");
                $this->sent[] = [$host, $bytes];
            }

            public function probe(string $host, int $port, float $timeout): bool
            {
                return ! in_array($host, $this->down, true);
            }
        };
        $this->app->instance(Transport::class, $this->net);
    }

    public function test_windows_queue_names_may_hold_spaces_but_never_shell_characters(): void
    {
        config(['pos.devices.spooler' => 'windows']);
        $this->assertTrue(CupsSpooler::validName('EPSON TM-T20III Receipt (USB)'));
        $this->assertTrue(CupsSpooler::validName('\\\\FRONTDESK\\Receipt Printer'));   // a printer shared by another computer
        foreach (['x; calc', '\\\\PC\\', '\\\\PC\\a;b', 'a|b', '$(whoami)', 'p`q', 'a&b', ' lead', ''] as $bad) {
            $this->assertFalse(CupsSpooler::validName($bad), $bad);
        }
        config(['pos.devices.spooler' => 'cups']);
        $this->assertFalse(CupsSpooler::validName('has space'));
    }

    public function test_windows_spooler_lists_checks_and_prints_raw(): void
    {
        config(['pos.devices.spooler' => 'windows']);
        Process::fake([
            '*Get-Printer | ForEach-Object*' => Process::result("Kitchen (USB)\r\nEPSON TM-T20III Receipt\r\nbad;name\r\n"),
            '*PrinterStatus*' => Process::result('Normal|False'),
            '*raw-print.ps1*' => Process::result('', '', 0),
        ]);
        $sp = new CupsSpooler;
        $queues = $sp->queues();
        $this->assertContains('EPSON TM-T20III Receipt', $queues);
        $this->assertContains('Kitchen (USB)', $queues);
        $this->assertNotContains('bad;name', $queues);   // the invalid name is dropped
        $this->assertTrue($sp->status('EPSON TM-T20III Receipt')['ok']);
        $sp->send('EPSON TM-T20III Receipt', "\x1b@hello");
        Process::assertRan(fn ($p) => is_array($p->command) && in_array('-File', $p->command, true) && in_array('EPSON TM-T20III Receipt', $p->command, true));
        Process::assertRan(fn ($p) => ($p->environment['POS_PRINTER'] ?? null) === 'EPSON TM-T20III Receipt');   // the name travelled as an environment value
    }

    public function test_windows_offline_printer_reads_as_not_ok_and_a_failed_write_is_a_device_error(): void
    {
        config(['pos.devices.spooler' => 'windows']);
        Process::fake(['*PrinterStatus*' => Process::result('Normal|True'), '*raw-print.ps1*' => Process::result('', 'Cannot open printer', 1)]);
        $sp = new CupsSpooler;
        $this->assertFalse($sp->status('Till')['ok']);
        $this->expectException(DeviceException::class);
        $sp->send('Till', 'x');
    }

    public function test_readiness_needs_a_working_receipt_printer(): void
    {
        $svc = app(DeviceService::class);
        $hw = app(Hardware::class);
        $this->assertFalse($hw->report()['ready']);                                  // nothing assigned
        $p = $svc->save(['name' => 'Till printer', 'type' => 'printer', 'host' => '192.168.1.60', 'port' => 9100]);
        $svc->assign('receipt_printer', $p);
        $r = $hw->report(true);
        $this->assertTrue($r['ready']);
        $this->assertSame('ok', collect($r['items'])->firstWhere('role', 'receipt_printer')['state']);
        $this->assertSame('missing', collect($r['items'])->firstWhere('role', 'scanner')['state']);
        $this->net->down[] = '192.168.1.60';
        $r = $hw->report(true);
        $this->assertFalse($r['ready']);
        $this->assertSame('fail', collect($r['items'])->firstWhere('role', 'receipt_printer')['state']);
    }

    public function test_check_can_print_a_slip_on_each_printer(): void
    {
        $svc = app(DeviceService::class);
        $svc->assign('receipt_printer', $svc->save(['name' => 'A', 'type' => 'printer', 'host' => '192.168.1.61']));
        $this->signIn('Kerry')->postJson('/api/tools/hardware/check', ['slips' => true])->assertOk()->assertJsonPath('ready', true);
        $this->assertCount(1, $this->net->sent);
        $this->signIn('James')->postJson('/api/tools/hardware/check')->assertStatus(403);
    }

    public function test_scanner_and_display_become_ok_once_seen_working(): void
    {
        $svc = app(DeviceService::class);
        $svc->assign('scanner', $svc->save(['name' => 'Scanner', 'type' => 'scanner']));
        $svc->assign('customer_display', $svc->save(['name' => 'Screen 2', 'type' => 'display']));
        $find = fn (string $role) => collect($this->signIn('Kerry')->getJson('/api/tools/hardware')->json('items'))->firstWhere('role', $role);
        $this->assertSame('unverified', $find('scanner')['state']);
        $this->assertSame('unverified', $find('customer_display')['state']);
        $this->signIn('Lily')->postJson('/api/scanner/seen')->assertOk();            // any signed-in employee's till reports a scan
        $this->signIn('Lily')->getJson('/api/display/current')->assertOk();
        $this->assertSame('ok', $find('scanner')['state']);
        $this->assertSame('ok', $find('customer_display')['state']);
        $this->assertSame(2, Device::count());
    }
}

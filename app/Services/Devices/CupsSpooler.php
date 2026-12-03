<?php

namespace App\Services\Devices;

use Illuminate\Support\Facades\Process;

/**
 * Printers installed on the machine that runs the POS (CUPS on Linux and macOS: USB, shared and network queues alike).
 * Raw ESC/POS bytes are handed to the queue with `lp -o raw`. "Sent" here means CUPS accepted the job into its queue;
 * CUPS then delivers it, so a printer that is switched off shows up in the queue rather than as an error here.
 * A queue name is only ever passed as a single argument (never through a shell) and is checked against a strict pattern.
 */
class CupsSpooler
{
    public const NAME_PATTERN = '/^[A-Za-z0-9_.@-]{1,127}$/';
    /** Windows queue names routinely hold spaces and brackets ("EPSON TM-T20III Receipt (USB)"). They are still only ever one argument. */
    public const WINDOWS_NAME_PATTERN = '/^(?:\\\\\\\\[A-Za-z0-9_.-]{1,63}\\\\)?[A-Za-z0-9 _.@()\\-]{1,127}$/';   // also a shared printer: two backslashes, the computer, a backslash, the name

    /** The desktop app on Windows prints through the Windows spooler; Linux and macOS use CUPS. POS_SPOOLER=windows|cups overrides. */
    public static function windows(): bool
    {
        return (string) (config('pos.devices.spooler') ?: (PHP_OS_FAMILY === 'Windows' ? 'windows' : 'cups')) === 'windows';
    }

    public static function validName(string $queue): bool
    {
        return (bool) preg_match(self::windows() ? self::WINDOWS_NAME_PATTERN : self::NAME_PATTERN, $queue) && trim($queue) === $queue;
    }

    private function ps(string $command, array $env = [], int $timeout = 10): \Illuminate\Contracts\Process\ProcessResult
    {
        return Process::timeout($timeout)->env($env)->run(['powershell', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $command]);
    }

    public function available(): bool
    {
        if (self::windows()) {
            try {
                return $this->ps('$PSVersionTable.PSVersion.Major', [], 8)->successful();   // PowerShell itself is what we need
            } catch (\Throwable) {
                return false;
            }
        }
        try {
            return Process::timeout(3)->run(['lpstat', '-r'])->successful();
        } catch (\Throwable) {
            return false;   // no CUPS tools on this machine
        }
    }

    /** @return list<string> queue names */
    public function queues(): array
    {
        if (self::windows()) {
            // Three sources, because a POS started as a service or under another Windows user does not always see every printer
            // through Get-Printer: the print service's own list (Win32_Printer) and the registry list are machine-wide.
            $scripts = [
                'Get-Printer | ForEach-Object { $_.Name }',
                'Get-CimInstance Win32_Printer | ForEach-Object { $_.Name }',
                'Get-ChildItem "HKLM:\\SYSTEM\\CurrentControlSet\\Control\\Print\\Printers" | ForEach-Object { $_.PSChildName }',
            ];
            $names = [];
            foreach ($scripts as $cmd) {
                try {
                    $r = $this->ps($cmd);
                } catch (\Throwable) {
                    continue;
                }
                if ($r->successful()) {
                    foreach (preg_split('/\R/', $r->output()) ?: [] as $n) {
                        $n = trim($n);
                        if ($n !== '' && self::validName($n)) {
                            $names[] = $n;
                        }
                    }
                }
            }
            $names = array_values(array_unique($names));
            sort($names, SORT_NATURAL | SORT_FLAG_CASE);

            return $names;
        }
        try {
            $r = Process::timeout(5)->run(['lpstat', '-e']);
        } catch (\Throwable) {
            return [];
        }
        if (! $r->successful()) {
            return [];
        }
        $names = array_filter(array_map('trim', preg_split('/\R/', $r->output()) ?: []), fn ($n) => $n !== '' && preg_match(self::NAME_PATTERN, $n));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values(array_unique($names));
    }

    /** @return array{ok: bool, message: string} */
    public function status(string $queue): array
    {
        $this->assertName($queue);
        if (self::windows()) {
            return $this->windowsStatus($queue);
        }
        try {
            $r = Process::timeout(5)->run(['lpstat', '-p', $queue]);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'The printing system (CUPS) is not available on the POS machine.'];
        }
        $text = trim($r->output().' '.$r->errorOutput());
        if (! $r->successful()) {
            return ['ok' => false, 'message' => $text !== '' ? mb_substr($text, 0, 200) : 'That printer is not installed on the POS machine.'];
        }
        if (stripos($text, 'disabled') !== false) {
            return ['ok' => false, 'message' => mb_substr($text, 0, 200)];
        }

        return ['ok' => true, 'message' => mb_substr($text, 0, 200)];
    }

    /** @throws DeviceException */
    public function send(string $queue, string $bytes): void
    {
        $this->assertName($queue);
        if (self::windows()) {
            $this->windowsSend($queue, $bytes);

            return;
        }
        try {
            $r = Process::timeout(15)->input($bytes)->run(['lp', '-d', $queue, '-o', 'raw']);
        } catch (\Throwable $e) {
            throw new DeviceException('The printing system (CUPS) could not be reached.');
        }
        if (! $r->successful()) {
            $why = trim($r->errorOutput()) ?: 'the queue refused the job';
            throw new DeviceException('Printer '.$queue.': '.mb_substr($why, 0, 160));
        }
    }

    /** @return array{ok: bool, message: string} */
    private function windowsStatus(string $queue): array
    {
        try {
            // The name travels in an environment variable, never inside the command text.
            $r = $this->ps('$p = Get-Printer -Name $env:POS_PRINTER -ErrorAction SilentlyContinue; if ($p) { "$($p.PrinterStatus)|$($p.WorkOffline)" } else { '
                .'$w = Get-CimInstance Win32_Printer | Where-Object { $_.Name -eq $env:POS_PRINTER } | Select-Object -First 1; '
                .'if (-not $w) { exit 1 }; $s = @{ 1 = "Other"; 2 = "Unknown"; 3 = "Normal"; 4 = "Printing"; 5 = "WarmingUp"; 6 = "Stopped"; 7 = "Offline" }[[int]$w.PrinterStatus]; "$s|$($w.WorkOffline)" }', ['POS_PRINTER' => $queue]);
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'Windows printing could not be reached.'];
        }
        if (! $r->successful()) {
            return ['ok' => false, 'message' => 'That printer is not installed on this computer.'];
        }
        [$state, $offline] = array_pad(explode('|', trim($r->output()), 2), 2, '');
        if (strcasecmp($offline, 'True') === 0 || ! in_array(strtolower($state), ['normal', 'idle', 'printing', 'warmingup', 'tonerlow', 'powersave'], true)) {
            return ['ok' => false, 'message' => 'Printer '.$queue.' is '.($offline === 'True' ? 'offline' : strtolower($state)).'.'];
        }

        return ['ok' => true, 'message' => 'Printer '.$queue.' is ready.'];
    }

    /** @throws DeviceException */
    private function windowsSend(string $queue, string $bytes): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'posprn');
        file_put_contents($tmp, $bytes);
        try {
            $r = Process::timeout(20)->run(['powershell', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', base_path('resources/windows/raw-print.ps1'), '-Printer', $queue, '-Path', $tmp]);
        } catch (\Throwable) {
            throw new DeviceException('Windows printing could not be reached.');
        } finally {
            @unlink($tmp);
        }
        if (! $r->successful()) {
            throw new DeviceException('Printer '.$queue.': '.mb_substr(trim($r->errorOutput()) ?: 'the printer refused the job', 0, 160));
        }
    }

    private function assertName(string $queue): void
    {
        if (! self::validName($queue)) {
            throw new DeviceException('That printer name is not valid.');
        }
    }
}

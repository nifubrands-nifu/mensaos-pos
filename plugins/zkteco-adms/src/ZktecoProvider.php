<?php

namespace Plugins\ZktecoAdms;

use App\Plugins\AbstractAttendanceSource;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ZKTeco "ADMS" push protocol: the reader calls /iclock/cdata (handshake with GET, records with POST table=ATTLOG)
 * and /iclock/getrequest (command poll). Each ATTLOG line is: PIN <tab> YYYY-MM-DD HH:MM:SS <tab> status <tab> verify ...
 * Unknown readers get 403; records are answered "OK: n" once handled so the reader does not resend them.
 */
class ZktecoProvider extends AbstractAttendanceSource
{
    public function handle(Request $request, string $path, \Closure $record, \Closure $knownDevice): Response
    {
        $serial = trim((string) $request->query('SN', ''));
        if ($serial === '' || ! $knownDevice($serial)) {
            return $this->text('Unknown device', 403);
        }
        $path = strtolower(trim($path, '/'));

        if ($path === 'getrequest') {
            return $this->text('OK');   // no commands for the reader
        }
        if ($path === 'devicecmd') {
            return $this->text('OK');
        }
        if ($path !== 'cdata') {
            return $this->text('Not found', 404);
        }
        if ($request->isMethod('GET')) {
            // Handshake: tell the reader to push attendance records as they happen.
            return $this->text("GET OPTION FROM: {$serial}\nErrorDelay=60\nDelay=30\nTransTimes=00:00;14:05\nTransInterval=1\nTransFlag=TransData AttLog\nRealtime=1\nEncrypt=0");
        }

        if (strtoupper((string) $request->query('table', '')) !== 'ATTLOG') {
            return $this->text('OK: 0');   // other tables (operation logs, user data) are not used
        }

        $tz = $this->zone();
        $in = $this->codes((string) $this->cfg('in_codes', '0,4'));
        $out = $this->codes((string) $this->cfg('out_codes', '1,5'));
        $handled = 0;
        foreach (preg_split('/\r\n|\r|\n/', (string) $request->getContent()) ?: [] as $line) {
            $f = explode("\t", trim($line));
            if (count($f) < 3 || $f[0] === '') {
                continue;
            }
            try {
                $at = new \DateTimeImmutable($f[1], $tz);
            } catch (\Throwable) {
                continue;
            }
            $code = (string) (int) $f[2];
            $event = in_array($code, $in, true) ? 'CLOCK_IN' : (in_array($code, $out, true) ? 'CLOCK_OUT' : null);
            if ($event === null) {
                $handled++;   // a break or overtime code we do not map: acknowledged, deliberately not recorded

                continue;
            }
            $record($serial, $f[0], $event, $at, ['verify' => $f[3] ?? null, 'status_code' => $code]);
            $handled++;
        }

        return $this->text('OK: '.$handled);
    }

    public function test(): array
    {
        try {
            $this->zone();
        } catch (\Throwable) {
            return ['ok' => false, 'message' => 'The time zone is not valid.'];
        }

        return ['ok' => true, 'message' => 'Settings are valid. Readers must be pointed at this server (see the address above) and registered under Tools with their serial number; the reader\'s own status shows there once it reports in.'];
    }

    private function zone(): \DateTimeZone
    {
        return new \DateTimeZone((string) $this->cfg('timezone', 'Africa/Nairobi'));
    }

    /** @return list<string> */
    private function codes(string $csv): array
    {
        return array_values(array_filter(array_map(fn ($c) => (string) (int) trim($c), explode(',', $csv)), fn ($c) => $c !== ''));
    }

    private function text(string $body, int $status = 200): Response
    {
        return new Response($body, $status, ['Content-Type' => 'text/plain']);
    }
}

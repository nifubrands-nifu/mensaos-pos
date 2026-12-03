<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Plugin;
use App\Plugins\PluginManager;
use App\Services\Attendance\AttendanceFeed;
use App\Services\Devices\DeviceService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where readers push records (ZKTeco: /iclock/*), and where devices or their agents report in (heartbeat).
 * No browser session: readers are recognised by their registered serial number, agents by their device token.
 * Failures never reach the POS; a record the server could not store is answered with an error so the reader resends it.
 */
class DevicePushController extends Controller
{
    public function iclock(Request $request, PluginManager $plugins, AttendanceFeed $feed, string $path): Response
    {
        $row = Plugin::where('type', 'attendance')->where('enabled', true)->orderBy('id')->first();
        if (! $row) {
            return new Response('Not available', 404, ['Content-Type' => 'text/plain']);
        }

        return $plugins->guard($row->id, fn ($p) => $p->handle(
            $request, $path,
            fn (string $serial, string $pin, string $event, \DateTimeInterface $at, array $meta = []) => $feed->ingest($row->id, $serial, $pin, $event, $at, $meta),
            function (string $serial) use ($feed): bool {
                if (! $feed->knownDevice($serial)) {
                    return false;
                }
                $feed->seen($serial);   // any contact from a registered reader counts as it being online

                return true;
            },
        ), fn () => new Response('ERROR', 500, ['Content-Type' => 'text/plain']));
    }

    public function heartbeat(Request $request, DeviceService $devices)
    {
        $in = $request->validate(['token' => ['required', 'string', 'max:80'], 'status' => ['nullable', 'string', 'max:16'], 'message' => ['nullable', 'string', 'max:250']]);
        $d = $devices->heartbeat($in['token'], $in['status'] ?? null, $in['message'] ?? null);

        return $d ? response()->json(['ok' => true]) : response()->json(['ok' => false, 'code' => 'UNAUTHORIZED', 'error' => 'Unknown device.'], 403);
    }
}

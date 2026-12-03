<?php

namespace App\Http\Middleware;

use App\Services\Hub\Pairing;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The primary POS answers other machines on the restaurant network. This machine's own window is trusted;
 * everything else must be a device that was paired with a one-time code (X-Device-Token).
 *
 * The desktop app puts a small HTTPS gateway in front of PHP and tells PHP the real caller in X-Hub-Client-Ip.
 * That header is believed only when the request itself comes from this machine (PHP listens on 127.0.0.1 only).
 */
class LanGuard
{
    /** Open to unpaired machines: the pairing handshake itself, the status the setup screens read, and look-and-feel assets. */
    private const OPEN = ['api/hub/pair', 'api/hub/ping', 'api/install/status', 'api/install/activate', 'api/theme', 'api/csrf', 'api/v1/theme'];

    public static function clientIp(Request $request): string
    {
        $peer = (string) $request->server('REMOTE_ADDR', '');
        if (self::loopback($peer) && ($h = trim((string) $request->header('X-Hub-Client-Ip'))) !== '' && filter_var($h, FILTER_VALIDATE_IP)) {
            return $h;
        }

        return $peer;
    }

    public static function loopback(string $ip): bool
    {
        return $ip === '::1' || str_starts_with($ip, '127.') || $ip === '::ffff:127.0.0.1';
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('pos.hub.lan_requires_pairing') || ! $request->is('api/*') || $request->is(...self::OPEN)) {
            return $next($request);
        }
        $ip = self::clientIp($request);
        if (self::loopback($ip)) {
            return $next($request);
        }
        $device = Pairing::find((string) $request->header('X-Device-Token'));
        if (! $device) {
            return response()->json(['ok' => false, 'error' => 'This device is not paired with the main till.', 'code' => 'DEVICE_NOT_PAIRED'], 401);
        }
        Pairing::touch($device, $ip);
        $request->attributes->set('hub_device', $device);

        return $next($request);
    }
}

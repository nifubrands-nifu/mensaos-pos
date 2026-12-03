<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\LanGuard;
use App\Exceptions\ApiException;
use App\Services\Hub\Pairing;
use App\Services\Hub\Replica;
use App\Services\Sync\SyncState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The primary POS as the restaurant's hub: pair tills and phones, see who is connected, switch one off. */
class HubController extends Controller
{
    /** A manager asks for a pairing code; the page shows it as a QR code that opens the pair address on the phone. */
    public function code(Request $r): JsonResponse
    {
        $in = $r->validate(['kind' => ['required', 'in:'.implode(',', Pairing::KINDS)]]);
        $code = Pairing::newCode($in['kind'], $r->user()->id);
        $base = rtrim((string) (config('pos.hub.public_url') ?: $r->getSchemeAndHttpHost()), '/');

        return response()->json(['ok' => true, 'code' => $code, 'expires_in' => 600, 'url' => $base.'/pair?code='.$code.'&kind='.$in['kind'], 'base' => $base]);
    }

    /** The phone redeems the code (public, throttled) and keeps the token. */
    public function pair(Request $r): JsonResponse
    {
        $in = $r->validate(['code' => ['required', 'string', 'max:20'], 'name' => ['nullable', 'string', 'max:60']]);

        return response()->json(['ok' => true] + Pairing::redeem($in['code'], (string) ($in['name'] ?? ''), LanGuard::clientIp($r)));
    }

    /** A device checks it is still welcome. Loopback callers (the main till itself) are always welcome. */
    public function ping(Request $r): JsonResponse
    {
        $ip = LanGuard::clientIp($r);
        $d = Pairing::find((string) $r->header('X-Device-Token'));
        if ($d) {
            Pairing::touch($d, $ip);
        }

        return response()->json(['ok' => true, 'paired' => (bool) $d, 'local' => LanGuard::loopback($ip), 'device' => $d ? ['name' => $d->name, 'kind' => $d->kind] : null,
            'role' => (string) config('pos.hub.role'), 'epoch' => Replica::epoch(), 'backup_url' => SyncState::get('hub_backup_url')]);
    }

    // ---- backup till: only a device paired as kind "backup" may copy the database

    private function backupOnly(Request $r): void
    {
        if (($r->attributes->get('hub_device')->kind ?? null) !== 'backup') {
            throw new ApiException('Only a paired backup till may do that.', 'BACKUP_ONLY', 403);
        }
    }

    public function replicaManifest(Request $r): JsonResponse
    {
        $this->backupOnly($r);

        return response()->json(['ok' => true] + Replica::snapshot()['manifest']);
    }

    public function replicaSnapshot(Request $r)
    {
        $this->backupOnly($r);
        $snap = Replica::snapshot(120);                           // the manifest the backup just read and this file are the same snapshot

        return response()->download($snap['file'], 'pos.sqlite', ['X-Replica-Sha256' => $snap['manifest']['sha256'], 'X-Replica-Epoch' => (string) $snap['manifest']['epoch']]);
    }

    public function replicaPki(Request $r): JsonResponse
    {
        $this->backupOnly($r);

        return response()->json(['ok' => true, 'ca' => Replica::pki()]);
    }

    public function replicaRegister(Request $r): JsonResponse
    {
        $this->backupOnly($r);
        Replica::register((string) $r->validate(['url' => ['required', 'string', 'max:120']])['url']);

        return response()->json(['ok' => true]);
    }

    public function devices(): JsonResponse
    {
        $rows = DB::table('hub_devices')->orderBy('name')->get()->map(fn ($d) => [
            'id' => $d->id, 'name' => $d->name, 'kind' => $d->kind, 'last_ip' => $d->last_ip, 'last_seen_at' => $d->last_seen_at, 'revoked' => $d->revoked_at !== null,
            'online' => $d->revoked_at === null && $d->last_seen_at && strtotime((string) $d->last_seen_at) > time() - 120,
        ]);

        return response()->json(['ok' => true, 'devices' => $rows]);
    }

    public function revoke(int $id): JsonResponse
    {
        $n = DB::table('hub_devices')->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        abort_if($n === 0, 404);

        return response()->json(['ok' => true]);
    }
}

<?php

namespace App\Services\Hub;

use App\Exceptions\ApiException;
use App\Services\Sync\SyncState;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A backup till keeps a warm copy of the main till's database and can take over.
 * The copy is a whole consistent snapshot (SQLite VACUUM INTO) fetched every few minutes, so what a takeover can lose is
 * at most the sales since the last copy; the cloud has most of those as sync events. Promotion bumps the "epoch";
 * the Back Office refuses any till with an older epoch, so the old main till can never write into the cloud again (split brain).
 */
final class Replica
{
    public static function epoch(): int
    {
        try {
            return max(1, (int) SyncState::get('hub_epoch', 1));
        } catch (Throwable) {
            return 1;                                         // tables not migrated yet
        }
    }

    public static function dir(): string
    {
        $d = DbBackup::dir().'/replica';
        is_dir($d) || mkdir($d, 0775, true);

        return $d;
    }

    /** @return array{file: string, manifest: array<string, mixed>} a snapshot at most $maxAge seconds old */
    public static function snapshot(int $maxAge = 30): array
    {
        $snaps = glob(self::dir().'/snap-*.sqlite') ?: [];
        rsort($snaps);
        $file = $snaps[0] ?? null;
        if (! $file || filemtime($file) < time() - $maxAge) {
            $name = 'replica/snap-'.date('YmdHis').'-'.bin2hex(random_bytes(2)).'.sqlite';
            $file = DbBackup::run(null, $name)['file'];
            foreach (array_slice(array_diff(glob(self::dir().'/snap-*.sqlite') ?: [], [$file]), 0) as $old) {
                @unlink($old);                                // best effort: a download in progress on Windows keeps its file
            }
        }

        return ['file' => $file, 'manifest' => [
            'epoch' => self::epoch(), 'generated_at' => date('c', (int) filemtime($file)), 'bytes' => (int) filesize($file), 'sha256' => hash_file('sha256', $file),
            'last_event_id' => (int) DB::table('sync_outbox')->max('id'), 'terminal' => (string) config('pos.sync.terminal'),
        ]];
    }

    /** The restaurant's certificate authority, for a backup till that may have to take over the network name. */
    public static function pki(): array
    {
        $f = rtrim((string) config('pos.hub.pki_dir'), '/\\').DIRECTORY_SEPARATOR.'ca.json';
        if (! config('pos.hub.pki_dir') || ! is_file($f)) {
            throw new ApiException('This till has no certificate authority to share.', 'NO_PKI', 404);
        }

        return (array) json_decode((string) file_get_contents($f), true);
    }

    public static function register(string $url): void
    {
        if (! preg_match('#^https://[A-Za-z0-9.-]+(:\d{2,5})?$#', $url)) {
            throw new ApiException('The backup address must look like https://192.168.1.21:8443', 'BAD_VALUE', 422);
        }
        SyncState::put('hub_backup_url', $url);
    }

    /** Run on the backup till after its copy of the database is in place. Returns the new epoch. */
    public static function promote(): int
    {
        $epoch = self::epoch() + 1;
        SyncState::put('hub_epoch', $epoch);
        SyncState::put('fenced', false);
        SyncState::put('hub_backup_url', null);
        SyncState::put('promoted_at', now()->toIso8601String());

        return $epoch;
    }
}

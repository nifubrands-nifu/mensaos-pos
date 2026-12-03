<?php

namespace App\Services\Hub;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use PDO;

/** Hot backups of the till's SQLite database (VACUUM INTO gives a consistent copy while sales continue) and restore. */
final class DbBackup
{
    public static function dbPath(): string
    {
        $c = (array) config('database.connections.'.config('database.default'));
        if (($c['driver'] ?? '') !== 'sqlite' || ! is_file((string) $c['database'])) {
            throw new ApiException('Backups apply to the SQLite till database.', 'NOT_SQLITE', 422);
        }

        return (string) $c['database'];
    }

    public static function dir(): string
    {
        $d = (string) (config('pos.hub.backup_dir') ?: storage_path('app/backups'));
        is_dir($d) || mkdir($d, 0775, true);

        return $d;
    }

    /** @return array{file: string, bytes: int, kept: int} */
    public static function run(?int $keep = null, ?string $name = null): array
    {
        self::dbPath();
        $file = self::dir().'/'.($name ?? 'pos-'.date('Ymd-His').'.sqlite');
        if (file_exists($file)) {
            unlink($file);
        }
        DB::connection()->getPdo()->exec("VACUUM INTO '".str_replace("'", "''", $file)."'");
        $problem = self::check($file);
        if ($problem !== null) {
            @unlink($file);
            throw new ApiException('The backup failed its integrity check: '.$problem, 'BACKUP_BAD', 500);
        }

        return ['file' => $file, 'bytes' => (int) filesize($file), 'kept' => self::prune($keep ?? (int) config('pos.hub.backup_keep', 14))];
    }

    /** null when the file is a healthy SQLite database. */
    public static function check(string $file): ?string
    {
        try {
            $pdo = new PDO('sqlite:'.$file);
            $r = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
            $tables = (int) $pdo->query("SELECT count(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return $r !== 'ok' ? $r : ($tables === 0 ? 'the file has no tables' : null);
    }

    /** Keeps the newest $keep dated backups (pre-restore copies are never pruned). Returns how many remain. */
    public static function prune(int $keep): int
    {
        $files = glob(self::dir().'/pos-*.sqlite') ?: [];
        rsort($files);
        foreach (array_slice($files, max(1, $keep)) as $old) {
            @unlink($old);
        }

        return min(count($files), max(1, $keep));
    }

    /** @return list<string> newest first */
    public static function list(): array
    {
        $files = glob(self::dir().'/*.sqlite') ?: [];
        rsort($files);

        return $files;
    }

    /** Puts a backup in place of the live database. The till must not be running (the desktop app stops it first). Keeps a copy of what it replaces. */
    public static function restore(string $file): string
    {
        if (! is_file($file)) {
            throw new ApiException('Backup file not found.', 'NOT_FOUND', 404);
        }
        if (($p = self::check($file)) !== null) {
            throw new ApiException('That file is not a healthy backup: '.$p, 'BACKUP_BAD', 422);
        }
        $live = self::dbPath();
        $before = self::dir().'/pre-restore-'.date('Ymd-His').'.sqlite';
        DB::disconnect();
        copy($live, $before);
        foreach (['-wal', '-shm'] as $ext) {
            @unlink($live.$ext);
        }
        copy($file, $live);

        return $before;
    }
}

<?php

namespace Tests\Feature;

use App\Services\Hub\DbBackup;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Runs against a real SQLite file (backups cannot be taken of an in-memory test database). */
class DbBackupTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/posbk'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        touch($this->dir.'/till.sqlite');
        config(['database.connections.sqlite.database' => $this->dir.'/till.sqlite', 'pos.hub.backup_dir' => $this->dir.'/bk']);
        DB::purge('sqlite');
        DB::statement('create table sales (id integer primary key, total integer)');
        DB::table('sales')->insert(['total' => 100]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        foreach (array_merge(glob($this->dir.'/bk/*') ?: [], glob($this->dir.'/*') ?: []) as $f) {
            @unlink($f);
        }
        @rmdir($this->dir.'/bk');
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_backup_is_consistent_and_restore_brings_it_back(): void
    {
        $r = DbBackup::run();
        $this->assertFileExists($r['file']);
        $this->assertNull(DbBackup::check($r['file']));
        DB::table('sales')->insert(['total' => 250]);                 // a sale made after the backup
        $before = DbBackup::restore($r['file']);
        $this->assertFileExists($before);                              // what was replaced is kept
        DB::purge('sqlite');
        $this->assertSame([100], DB::table('sales')->pluck('total')->all());
    }

    public function test_damaged_file_is_refused_and_old_backups_are_pruned(): void
    {
        file_put_contents($this->dir.'/junk.sqlite', 'not a database');
        $this->assertNotNull(DbBackup::check($this->dir.'/junk.sqlite'));
        foreach (['pos-20260101-000000.sqlite', 'pos-20260102-000000.sqlite', 'pos-20260103-000000.sqlite'] as $n) {
            DbBackup::run(null, $n);
        }
        $this->assertSame(2, DbBackup::prune(2));
    }
}

<?php

namespace Tests\Feature;

use App\Services\Hub\DbBackup;
use App\Services\Hub\Replica;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** On a real SQLite file: the copy a backup till downloads is whole, described honestly, and older copies are cleared. */
class ReplicaSnapshotTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/posrep'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        touch($this->dir.'/till.sqlite');
        config(['database.connections.sqlite.database' => $this->dir.'/till.sqlite', 'pos.hub.backup_dir' => $this->dir.'/bk']);
        DB::purge('sqlite');
        DB::statement('create table sync_outbox (id integer primary key, event_id text)');
        DB::statement('create table sync_kv (key text primary key, value text)');
        DB::table('sync_outbox')->insert([['event_id' => 'a'], ['event_id' => 'b']]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        foreach ([...(glob($this->dir.'/bk/replica/*') ?: []), ...(glob($this->dir.'/bk/*') ?: []), ...(glob($this->dir.'/*') ?: [])] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir.'/bk/replica');
        @rmdir($this->dir.'/bk');
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_snapshot_is_healthy_and_its_manifest_matches_the_file(): void
    {
        $s = Replica::snapshot();
        $this->assertNull(DbBackup::check($s['file']));
        $this->assertSame(hash_file('sha256', $s['file']), $s['manifest']['sha256']);
        $this->assertSame(2, $s['manifest']['last_event_id']);
        $this->assertSame(1, $s['manifest']['epoch']);
        $this->assertSame($s['file'], Replica::snapshot()['file']);                  // a recent copy is reused
    }

    public function test_a_stale_copy_is_replaced_and_only_one_is_kept(): void
    {
        $first = Replica::snapshot()['file'];
        touch($first, time() - 600);
        $second = Replica::snapshot()['file'];
        $this->assertNotSame($first, $second);
        $this->assertFileDoesNotExist($first);
        $this->assertCount(1, glob($this->dir.'/bk/replica/snap-*.sqlite'));
    }
}

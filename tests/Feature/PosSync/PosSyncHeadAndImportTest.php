<?php

namespace Tests\Feature\PosSync;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosSyncHeadAndImportTest extends TestCase
{
    use InteractsWithPosSync, RefreshDatabase;

    protected function setUp(): void
    {
        $this->requireMysqlTestDatabase();
        parent::setUp();
        $this->setUpTerminal();
    }

    public function test_head_returns_the_current_revision_with_an_etag(): void
    {
        $this->sku('A');

        $this->sync('head')
            ->assertOk()
            ->assertExactJson(['revision' => $this->currentRevision()])
            ->assertHeader('ETag');
    }

    public function test_unchanged_head_returns_304(): void
    {
        $etag = $this->sync('head')->assertOk()->headers->get('ETag');

        $response = $this->sync('head', headers: ['If-None-Match' => $etag]);

        $response->assertStatus(304);
        $this->assertSame('', $response->getContent());
    }

    public function test_head_returns_200_with_new_etag_after_a_write(): void
    {
        $etag = $this->sync('head')->headers->get('ETag');

        $this->sku('NEW');

        $response = $this->sync('head', headers: ['If-None-Match' => $etag])->assertOk();
        $this->assertNotSame($etag, $response->headers->get('ETag'));
    }

    public function test_head_is_a_single_query_after_authentication(): void
    {
        $this->sync('head')->assertOk(); // warm up: last_seen_at write

        DB::enableQueryLog();
        $this->sync('head')->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');

        // 1 = terminal lookup (middleware), 1 = head itself.
        $this->assertCount(2, $queries, implode("\n", $queries));
    }

    public function test_sync_is_unavailable_while_an_import_is_running_or_failed(): void
    {
        $id = $this->import('running');

        $this->sync('head')->assertStatus(503)->assertHeader('Retry-After')
            ->assertJson(['error' => 'pricebook_unavailable', 'reason' => 'pricebook_import_running']);
        $this->sync('changes', ['since' => 0])->assertStatus(503);
        $this->sync('snapshot')->assertStatus(503);

        DB::table('pb_imports')->where('id', $id)->update(['status' => 'failed']);
        $this->sync('head')->assertStatus(503)->assertJson(['reason' => 'pricebook_import_failed']);
    }

    public function test_a_completed_import_forces_terminals_behind_it_to_resnapshot(): void
    {
        $this->sku('A');
        $held = $this->currentRevision(); // a terminal is fully synced here

        // Simulates ImportPricebookJob: TRUNCATE (invisible to triggers, so no
        // tombstones) followed by the reload, then the import is marked completed.
        $this->sku('RELOADED');
        DB::table('pb_imports')->insert($this->importRow('completed'));

        $this->sync('head')->assertOk(); // first request acknowledges the import
        $reset = $this->baseRevision();

        $this->assertSame($this->currentRevision(), $reset);
        $this->assertGreaterThan($held, $reset);

        $this->sync('changes', ['since' => $held])
            ->assertStatus(409)
            ->assertJson(['error' => 'snapshot_required', 'reset_revision' => $reset]);

        $this->sync('changes', ['since' => $reset])->assertOk();
    }

    public function test_imports_that_existed_before_deploy_do_not_block_sync(): void
    {
        // pb_sync_sequence.last_import_id is initialised to max(pb_imports.id)
        // by the migration; anything at or below it is ignored.
        $id = $this->import('failed');
        DB::table('pb_sync_sequence')->update(['last_import_id' => $id]);

        $this->sync('head')->assertOk();
    }

    public function test_reset_command_forces_resnapshot_and_clears_a_stuck_import(): void
    {
        $this->import('running');
        $this->sync('head')->assertStatus(503);

        $this->artisan('pos-sync:reset', ['--force' => true])->assertSuccessful();

        $this->sync('head')->assertOk();
        $this->sync('changes', ['since' => $this->baseRevision() - 1])->assertStatus(409);
    }

    public function test_a_fresh_install_requires_terminals_to_start_from_a_snapshot(): void
    {
        $base = $this->baseRevision();

        $this->assertGreaterThan(1_000_000_000_000_000, $base, 'sequence starts at a time-based floor');
        $this->assertLessThan(2 ** 53, $base, 'revisions must stay exact in JSON numbers');

        $this->sync('changes', ['since' => 0])->assertStatus(409)->assertJson(['error' => 'snapshot_required']);
        $this->sync('changes', ['since' => $base])->assertOk();
    }

    public function test_reset_after_a_backup_restore_never_reuses_a_revision_a_terminal_holds(): void
    {
        $this->sku('A');
        $terminalHolds = $this->currentRevision();

        // Simulate restoring an older backup: the counter goes backwards.
        DB::table('pb_sync_sequence')->update(['revision' => $terminalHolds - 5, 'reset_revision' => $terminalHolds - 10]);
        $this->travel(1)->seconds();

        $this->artisan('pos-sync:reset', ['--force' => true])->assertSuccessful();
        $this->sku('B');

        $this->assertGreaterThan($terminalHolds, $this->baseRevision());
        $this->sync('changes', ['since' => $terminalHolds])->assertStatus(409);
    }

    private function import(string $status): int
    {
        return DB::table('pb_imports')->insertGetId($this->importRow($status));
    }

    private function importRow(string $status): array
    {
        return ['file_path' => '/tmp/pb.xml', 'started_at' => now(), 'status' => $status];
    }
}

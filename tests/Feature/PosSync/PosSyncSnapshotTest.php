<?php

namespace Tests\Feature\PosSync;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PosSyncSnapshotTest extends TestCase
{
    use InteractsWithPosSync, RefreshDatabase;

    private ?string $dir = null;

    protected function setUp(): void
    {
        $this->requireMysqlTestDatabase();
        parent::setUp();
        $this->setUpTerminal();

        $this->dir = sys_get_temp_dir().'/pos-sync-test-'.bin2hex(random_bytes(4));
        config(['pos-sync.snapshot_path' => $this->dir]);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== null) {
            File::deleteDirectory($this->dir);
        }
        parent::tearDown();
    }

    public function test_snapshot_is_unavailable_until_generated(): void
    {
        $this->sync('snapshot')->assertStatus(503)->assertJson(['error' => 'snapshot_not_ready']);
    }

    public function test_generated_snapshot_contains_all_eight_tables_at_one_revision(): void
    {
        DB::table('pb_departments')->insert(['department_number' => '1', 'description' => 'GROCERY']);
        DB::table('pb_price_groups')->insert(['price_group_number' => 'PG', 'english_description' => 'PG', 'price' => '2.00']);
        DB::table('pb_price_group_quantity_pricing')->insert(['price_group_number' => 'PG', 'quantity' => 2, 'price' => '3.50']);
        $this->sku('A', ['price' => '1.50']);
        $this->upc('A', '111');
        DB::table('pb_sku_quantity_pricing')->insert(['item_number' => 'A', 'quantity' => 2, 'price' => '2.75']);
        DB::table('pb_sku_linked_skus')->insert(['item_number' => 'A', 'linked_item_number' => 'B', 'mandatory' => true]);
        DB::table('pb_sku_linkable_skus')->insert(['item_number' => 'A', 'linkable_item_number' => 'B']);
        $revision = $this->currentRevision();

        $this->artisan('pos-sync:snapshot')->assertSuccessful();

        $response = $this->sync('snapshot')->assertOk()
            ->assertHeader('Content-Type', 'application/gzip')
            ->assertHeader('X-Snapshot-Revision', (string) $revision);

        $file = $response->baseResponse->getFile()->getPathname();
        $this->assertSame('sha256='.hash_file('sha256', $file), $response->headers->get('X-Snapshot-Checksum'));

        $lines = array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", gzdecode(file_get_contents($file)))));
        $meta = array_shift($lines);
        $end = array_pop($lines);

        $this->assertSame(['type' => 'meta', 'revision' => $revision], array_intersect_key($meta, array_flip(['type', 'revision'])));
        $this->assertSame('end', $end['type']);
        $this->assertCount(8, $meta['tables']);
        $this->assertEqualsCanonicalizing($meta['tables'], array_unique(array_column($lines, 'table')));
        $this->assertSame(count($lines), array_sum($end['counts']));

        $sku = collect($lines)->firstWhere('table', 'pb_skus')['row'];
        $this->assertSame('1.50', $sku['price']);
        $this->assertArrayNotHasKey('french_description', $sku);
    }

    public function test_unchanged_revision_skips_regeneration_and_old_files_are_pruned(): void
    {
        $this->sku('A');
        $this->artisan('pos-sync:snapshot')->expectsOutputToContain('Snapshot snapshot-')->assertSuccessful();
        $this->artisan('pos-sync:snapshot')->expectsOutputToContain('already current')->assertSuccessful();

        foreach (['B', 'C', 'D'] as $item) {
            $this->sku($item);
            $this->artisan('pos-sync:snapshot')->assertSuccessful();
        }

        $this->assertCount(2, glob($this->dir.'/snapshot-*.ndjson.gz'));
        $this->assertFileExists($this->dir.'/snapshot-'.$this->currentRevision().'.ndjson.gz');
    }

    public function test_snapshot_is_not_generated_while_an_import_is_running(): void
    {
        DB::table('pb_imports')->insert(['file_path' => 'x', 'started_at' => now(), 'status' => 'running']);

        $this->artisan('pos-sync:snapshot')->expectsOutputToContain('Skipped')->assertSuccessful();
        $this->assertFileDoesNotExist($this->dir.'/manifest.json');
    }

    public function test_a_snapshot_older_than_the_last_reset_is_not_served(): void
    {
        $this->sku('A');
        $this->artisan('pos-sync:snapshot')->assertSuccessful();
        $this->sync('snapshot')->assertOk();

        $this->sku('B');
        $this->artisan('pos-sync:reset', ['--force' => true])->assertSuccessful();
        $this->sync('snapshot')->assertStatus(503);

        $this->artisan('pos-sync:snapshot')->assertSuccessful();
        $this->sync('snapshot')->assertOk();
    }

    public function test_snapshot_route_is_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'pos-sync:snapshot'));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events->first()->expression);
    }
}

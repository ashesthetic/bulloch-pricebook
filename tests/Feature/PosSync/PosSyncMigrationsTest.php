<?php

namespace Tests\Feature\PosSync;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Runs only the pricebook + POS sync migrations on a private in-memory SQLite
 * connection. This covers the SQLite trigger variant and the down() of every
 * new migration without touching the default test database. The MySQL
 * variant's up/down round-trip is exercised by the benchmark
 * (tests/Benchmark/PosSyncBenchmarkTest.php).
 */
class PosSyncMigrationsTest extends TestCase
{
    private const PRICEBOOK_MIGRATIONS = [
        '2024_01_01_000010_create_pb_imports_table.php',
        '2024_01_01_000020_create_pb_departments_table.php',
        '2024_01_01_000030_create_pb_price_groups_table.php',
        '2024_01_01_000040_create_pb_price_group_quantity_pricing_table.php',
        '2024_01_01_000050_create_pb_skus_table.php',
        '2024_01_01_000060_create_pb_sku_upcs_table.php',
        '2024_01_01_000070_create_pb_sku_quantity_pricing_table.php',
        '2024_01_01_000080_create_pb_sku_linked_skus_table.php',
        '2024_01_01_000081_add_mandatory_to_pb_sku_linked_skus.php',
        '2024_01_01_000090_create_pb_sku_linkable_skus_table.php',
        '2026_04_20_000003_add_missing_fields_to_pb_departments_table.php',
    ];

    private const SYNC_MIGRATIONS = [
        '2026_10_01_000001_create_pb_sync_sequence_table.php',
        '2026_10_01_000002_add_revision_to_pricebook_tables.php',
        '2026_10_01_000003_create_pb_deletions_table.php',
        '2026_10_01_000004_create_pb_sync_child_touches_table.php',
        '2026_10_01_000005_create_pos_terminals_table.php',
        '2026_10_01_000006_create_pos_sync_triggers.php',
    ];

    private const TABLES = [
        'pb_departments', 'pb_price_groups', 'pb_price_group_quantity_pricing', 'pb_skus',
        'pb_sku_upcs', 'pb_sku_quantity_pricing', 'pb_sku_linked_skus', 'pb_sku_linkable_skus',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.pos_sync_sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('pos_sync_sqlite');
        DB::setDefaultConnection('pos_sync_sqlite');

        $this->migrate(self::PRICEBOOK_MIGRATIONS);
    }

    public function test_existing_rows_are_backfilled_to_revision_1_and_child_parents_seeded(): void
    {
        DB::table('pb_skus')->insert(['item_number' => 'OLD', 'english_description' => 'X', 'price' => 1, 'department_number' => '1']);
        DB::table('pb_sku_upcs')->insert(['item_number' => 'OLD', 'upc' => '1']);

        $this->migrate(self::SYNC_MIGRATIONS);

        $this->assertSame(1, (int) DB::table('pb_skus')->value('revision'));
        $this->assertSame(1, (int) DB::table('pb_sku_upcs')->value('revision'));
        $this->assertSame(1, (int) DB::table('pb_sync_child_touches')->where('parent_key', 'OLD')->value('revision'));
        $sequence = DB::table('pb_sync_sequence')->first();
        $this->assertEqualsWithDelta(time() * 1_000_000, (int) $sequence->revision, 5_000_000);
        $this->assertSame((int) $sequence->revision, (int) $sequence->reset_revision);
    }

    public function test_sqlite_triggers_stamp_writes_touch_parents_and_write_tombstones(): void
    {
        $this->migrate(self::SYNC_MIGRATIONS);
        $f = (int) DB::table('pb_sync_sequence')->value('revision');

        DB::table('pb_skus')->insert([
            ['item_number' => 'A', 'english_description' => 'X', 'price' => 1, 'department_number' => '1'],
            ['item_number' => 'B', 'english_description' => 'Y', 'price' => 1, 'department_number' => '1'],
        ]);
        $this->assertSame([$f + 1, $f + 2], DB::table('pb_skus')->orderBy('item_number')->pluck('revision')->map(fn ($r) => (int) $r)->all());

        DB::table('pb_skus')->where('item_number', 'A')->update(['price' => 2]);
        $this->assertSame($f + 3, (int) DB::table('pb_skus')->where('item_number', 'A')->value('revision'));

        DB::table('pb_sku_upcs')->insert(['item_number' => 'A', 'upc' => '111']);           // f+4
        DB::table('pb_sku_upcs')->where('upc', '111')->update(['item_number' => 'B']);     // f+5, touches A and B
        $this->assertSame(['A' => $f + 5, 'B' => $f + 5], $this->touches());

        DB::table('pb_sku_upcs')->where('upc', '111')->delete();                            // f+6
        $this->assertSame(['A' => $f + 5, 'B' => $f + 6], $this->touches());

        DB::table('pb_skus')->where('item_number', 'B')->delete();                          // f+7
        $tombstone = DB::table('pb_deletions')->select('entity', 'key', 'revision')->first();
        $this->assertSame(['pb_skus', 'B', $f + 7], [$tombstone->entity, $tombstone->key, (int) $tombstone->revision]);
        $this->assertSame($f + 7, (int) DB::table('pb_sync_sequence')->value('revision'));
    }

    public function test_every_sync_migration_rolls_back_cleanly_and_reapplies(): void
    {
        DB::table('pb_skus')->insert(['item_number' => 'KEEP', 'english_description' => 'X', 'price' => '1.25', 'department_number' => '1']);
        $before = Schema::getColumnListing('pb_skus');

        $this->migrate(self::SYNC_MIGRATIONS);
        $this->assertTrue(Schema::hasColumn('pb_skus', 'revision'));

        Artisan::call('migrate:rollback', ['--database' => 'pos_sync_sqlite', '--step' => count(self::SYNC_MIGRATIONS), '--force' => true]);

        foreach (['pb_sync_sequence', 'pb_deletions', 'pb_sync_child_touches', 'pos_terminals'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should be dropped");
        }
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'revision'), "{$table}.revision should be dropped");
        }
        $this->assertSame([], DB::select("SELECT name FROM sqlite_master WHERE type = 'trigger'"));
        $this->assertSame($before, Schema::getColumnListing('pb_skus'));
        $this->assertSame(1, DB::table('pb_skus')->where('item_number', 'KEEP')->count(), 'existing data must survive rollback');

        // Writes work normally without the triggers, then the migrations reapply.
        DB::table('pb_skus')->where('item_number', 'KEEP')->update(['price' => '2.00']);
        $this->migrate(self::SYNC_MIGRATIONS);
        $this->assertSame(1, (int) DB::table('pb_skus')->where('item_number', 'KEEP')->value('revision'));
    }

    private function migrate(array $files): void
    {
        $code = Artisan::call('migrate', [
            '--database' => 'pos_sync_sqlite',
            '--path' => array_map(fn ($f) => database_path('migrations/'.$f), $files),
            '--realpath' => true,
            '--force' => true,
        ]);

        $this->assertSame(0, $code, Artisan::output());
    }

    private function touches(): array
    {
        return DB::table('pb_sync_child_touches')->where('child_table', 'pb_sku_upcs')
            ->orderBy('parent_key')->pluck('revision', 'parent_key')->map(fn ($r) => (int) $r)->all();
    }
}

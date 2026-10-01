<?php

namespace Tests\Benchmark;

use App\Models\PosTerminal;
use App\Services\PosSync\SnapshotStore;
use Database\Seeders\PosSyncBenchmarkSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Seeded POS sync benchmark against a real MySQL server.
 *
 *   POS_SYNC_BENCH=1 DB_CONNECTION=mysql DB_DATABASE=pricebook_sync_bench \
 *     php artisan test tests/Benchmark/PosSyncBenchmarkTest.php
 *
 * Each run creates its own new database (pricebook_sync_bench_<timestamp>)
 * so it always starts from a clean, pre-deploy schema. The database is left
 * behind for inspection; drop it by hand when done. Nothing here touches the
 * database named in DB_DATABASE beyond issuing CREATE DATABASE.
 *
 * Timings are in-process (no network) on the machine running the test.
 */
class PosSyncBenchmarkTest extends TestCase
{
    private const SYNC_MIGRATIONS = 6;

    private array $results = [];

    protected function setUp(): void
    {
        if (getenv('POS_SYNC_BENCH') !== '1' || getenv('DB_CONNECTION') !== 'mysql'
            || ! str_ends_with((string) getenv('DB_DATABASE'), '_bench')) {
            $this->markTestSkipped('Set POS_SYNC_BENCH=1 DB_CONNECTION=mysql DB_DATABASE=<name>_bench to run the benchmark.');
        }

        parent::setUp();

        $database = 'pricebook_sync_bench_'.date('Ymd_His');
        DB::statement("CREATE DATABASE `{$database}`");
        config(['database.connections.mysql.database' => $database]);
        DB::purge('mysql');
        DB::reconnect('mysql');

        config([
            'pos-sync.rate_limit_per_minute' => 100000,
            'pos-sync.snapshot_path' => sys_get_temp_dir().'/pos-sync-bench-'.bin2hex(random_bytes(4)),
        ]);

        $this->results['database'] = $database;
        $this->results['mysql'] = DB::selectOne('SELECT VERSION() AS v')->v;
    }

    protected function tearDown(): void
    {
        if (isset($this->results['database'])) {
            File::deleteDirectory(config('pos-sync.snapshot_path'));
            fwrite(STDOUT, "\n".json_encode($this->results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }

        parent::tearDown();
    }

    public function test_pos_sync_performance_at_store_scale(): void
    {
        // 1. Pre-deploy schema, seeded without triggers (the production starting point).
        $base = array_filter(glob(database_path('migrations/*.php')), fn ($f) => ! str_contains($f, '2026_10_01_'));
        $this->artisanOk('migrate', ['--path' => array_values($base), '--realpath' => true]);

        $this->results['seed_seconds_without_triggers'] = $this->time(fn () => (new PosSyncBenchmarkSeeder)->run());
        $this->results['rows'] = $this->counts();

        // 2. Deploy migrations against ~33k rows.
        $this->results['migrate_up_seconds'] = $this->time(function () use (&$output) {
            $output = $this->artisanOk('migrate');
        });
        $this->results['migrate_up_output'] = $this->migrationLines($output);
        $this->assertSame(0, DB::table('pb_skus')->whereNull('revision')->count());

        // 3. Rollback (down) with data present, then re-apply.
        $this->results['migrate_down_seconds'] = $this->time(fn () => $this->artisanOk('migrate:rollback', ['--step' => self::SYNC_MIGRATIONS]));
        $this->assertFalse(Schema::hasTable('pb_sync_sequence'));
        $this->assertFalse(Schema::hasColumn('pb_skus', 'revision'));
        $this->assertSame([], DB::select("SHOW TRIGGERS LIKE 'pb\\_%'"));
        $this->assertSame(PosSyncBenchmarkSeeder::SKUS, DB::table('pb_skus')->count(), 'rollback must not lose data');
        $this->results['migrate_reapply_seconds'] = $this->time(fn () => $this->artisanOk('migrate'));

        // 4. Snapshot generation.
        $store = app(SnapshotStore::class);
        $this->results['snapshot_seconds'] = $this->time(function () use ($store, &$manifest) {
            $manifest = $store->generate();
            $store->publish($manifest);
        });
        $this->results['snapshot_bytes'] = $manifest['size'];
        $this->results['snapshot_rows'] = array_sum($manifest['counts']);
        $this->assertLessThan(30, $this->results['snapshot_seconds']);

        // 5. Write cost with triggers: an import-style 500-row bulk insert batch x 10.
        $this->results['bulk_insert_5000_skus_seconds_with_triggers'] = $this->time(function () {
            foreach (array_chunk(range(1, 5000), 500) as $chunk) {
                DB::table('pb_skus')->insert(array_map(fn ($i) => [
                    'item_number' => sprintf('T%012d', $i), 'english_description' => 'TRIGGER COST',
                    'price' => '1.00', 'department_number' => '1',
                ], $chunk));
            }
        });

        // 6. Endpoints.
        $token = Str::random(64);
        PosTerminal::create(['name' => 'Bench', 'terminal_code' => 'BENCH', 'token_hash' => PosTerminal::hashToken($token)]);
        $auth = ['Authorization' => 'Bearer '.$token];

        $this->results['head_ms'] = $this->percentiles(50, fn () => $this->withHeaders($auth)->getJson('/api/pos/sync/head')->assertOk());

        // A typical delta: a 50-SKU price change + 10 UPC edits since the terminal's last sync.
        $since = (int) DB::table('pb_sync_sequence')->value('revision');
        $seeder = new PosSyncBenchmarkSeeder;
        foreach (range(1, 50) as $i) {
            DB::table('pb_skus')->where('item_number', $seeder->item($i * 211))->update(['price' => '4.49']);
        }
        foreach (range(1, 10) as $i) {
            DB::table('pb_sku_upcs')->insert(['item_number' => $seeder->item($i * 97), 'upc' => sprintf('9%012d', $i + time() % 1000000)]);
        }

        $this->results['delta_ms'] = $this->percentiles(50, function () use ($auth, $since) {
            $r = $this->withHeaders($auth)->getJson('/api/pos/sync/changes?since='.$since)->assertOk();
            $this->assertCount(50, $r->json('entities.pb_skus'));
            $this->assertCount(10, $r->json('child_sets.pb_sku_upcs'));
        });
        $this->assertLessThan(200, $this->results['delta_ms']['p95'], 'typical delta must respond in < 200ms');

        // 7. Worst-case delta: every SKU re-priced in one mass update (like a
        //    store-wide ModifierQueue change), synced at the maximum page size.
        $since = (int) DB::table('pb_sync_sequence')->value('revision');
        $this->results['mass_update_all_skus_seconds'] = $this->time(fn () => DB::table('pb_skus')->update(['price' => '5.00']));

        $pages = 0;
        $skus = 0;
        $this->results['mass_delta_run_seconds'] = $this->time(function () use ($auth, $since, &$pages, &$skus) {
            $url = '/api/pos/sync/changes?limit=1000&since='.$since;
            do {
                $r = $this->withHeaders($auth)->getJson($url)->assertOk();
                $pages++;
                $skus += count($r->json('entities.pb_skus'));
                $url = '/api/pos/sync/changes?limit=1000&cursor='.$r->json('next_cursor');
            } while (! $r->json('complete'));
        });
        $this->results['mass_delta_run_pages'] = $pages;
        $this->assertSame(DB::table('pb_skus')->count(), $skus);
    }

    private function artisanOk(string $command, array $args = []): string
    {
        $code = Artisan::call($command, $args + ['--force' => true]);
        $output = Artisan::output(); // fetch() empties the buffer, so read it once
        $this->assertSame(0, $code, $output);

        return $output;
    }

    private function migrationLines(string $output): array
    {
        return array_values(array_filter(array_map(
            fn ($l) => preg_replace('/\s*\.{3,}\s*/', ' ', trim($l)),
            explode("\n", $output),
        ), fn ($l) => str_contains($l, '2026_10_01')));
    }

    private function time(callable $fn): float
    {
        $start = hrtime(true);
        $fn();

        return round((hrtime(true) - $start) / 1e9, 3);
    }

    private function percentiles(int $runs, callable $fn): array
    {
        $fn(); // warm-up
        $samples = [];
        foreach (range(1, $runs) as $i) {
            $start = hrtime(true);
            $fn();
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
        sort($samples);

        return [
            'runs' => $runs,
            'p50' => round($samples[(int) floor($runs * 0.5)], 2),
            'p95' => round($samples[(int) ceil($runs * 0.95) - 1], 2),
            'max' => round(end($samples), 2),
        ];
    }

    private function counts(): array
    {
        return collect(['pb_departments', 'pb_price_groups', 'pb_price_group_quantity_pricing', 'pb_skus',
            'pb_sku_upcs', 'pb_sku_quantity_pricing', 'pb_sku_linked_skus', 'pb_sku_linkable_skus'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
    }
}

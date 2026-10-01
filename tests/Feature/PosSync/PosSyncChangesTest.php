<?php

namespace Tests\Feature\PosSync;

use App\Models\Pricebook\Sku;
use App\Models\Pricebook\SkuUpc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PosSyncChangesTest extends TestCase
{
    use InteractsWithPosSync, RefreshDatabase;

    protected function setUp(): void
    {
        $this->requireMysqlTestDatabase();
        parent::setUp();
        $this->setUpTerminal();
    }

    public function test_to_revision_is_pinned_across_every_page_of_a_run(): void
    {
        foreach (range(1, 7) as $i) {
            $this->sku("SKU{$i}");
        }
        $head = $this->currentRevision();

        $pages = $this->syncRun($this->baseRevision(), limit: 2);

        $this->assertGreaterThan(3, count($pages));
        $this->assertSame([$head], array_values(array_unique(array_column($pages, 'to_revision'))));
        $this->assertSame([$this->baseRevision()], array_values(array_unique(array_column($pages, 'from_revision'))));
        $this->assertTrue(end($pages)['complete']);
        $this->assertNull(end($pages)['next_cursor']);
        $this->assertEqualsCanonicalizing(
            array_map(fn ($i) => "SKU{$i}", range(1, 7)),
            $this->entityKeys($pages, 'pb_skus', 'item_number'),
        );
    }

    public function test_a_write_during_pagination_is_excluded_from_that_run_and_delivered_next_run(): void
    {
        foreach (range(1, 6) as $i) {
            $this->sku("SKU{$i}");
        }

        $pages = $this->syncRun($this->baseRevision(), limit: 2, betweenPages: function (int $served) {
            if ($served === 1) {
                // Lands after to_revision was pinned: one brand-new row, one
                // update to a row not yet served, one update to a served row.
                $this->sku('LATE');
                DB::table('pb_skus')->where('item_number', 'SKU6')->update(['price' => '9.99']);
                DB::table('pb_skus')->where('item_number', 'SKU1')->update(['price' => '8.88']);
            }
        });

        $to = $pages[0]['to_revision'];
        $served = $this->entityKeys($pages, 'pb_skus', 'item_number');

        $this->assertNotContains('LATE', $served);
        $this->assertSame(1, array_count_values($served)['SKU1'] ?? 0, 'served row must not be re-sent within the run');
        foreach (collect($pages)->flatMap(fn ($p) => $p['entities']['pb_skus']) as $row) {
            $this->assertLessThanOrEqual($to, $row['revision']);
        }

        // The next run picks up everything written mid-run.
        $next = $this->syncRun($to);
        $nextSkus = collect($next)->flatMap(fn ($p) => $p['entities']['pb_skus'])->keyBy('item_number');

        $this->assertEqualsCanonicalizing(['LATE', 'SKU6', 'SKU1'], $nextSkus->keys()->all());
        $this->assertSame('9.99', $nextSkus['SKU6']['price']);
        $this->assertSame('8.88', $nextSkus['SKU1']['price']);
    }

    public function test_child_writes_during_pagination_are_deferred_to_the_next_run(): void
    {
        $this->sku('A');
        $this->upc('A', '111');
        foreach (range(1, 4) as $i) {
            $this->sku("SKU{$i}");
        }

        $pages = $this->syncRun($this->baseRevision(), limit: 2, betweenPages: function (int $served) {
            if ($served === 1) {
                $this->upc('A', '222');
            }
        });

        $sets = collect($pages)->flatMap(fn ($p) => $p['child_sets']['pb_sku_upcs']);
        $this->assertFalse($sets->has('A'), 'a set changed after to_revision must not be served in this run');

        $next = collect($this->syncRun($pages[0]['to_revision']))->flatMap(fn ($p) => $p['child_sets']['pb_sku_upcs']);
        $this->assertEqualsCanonicalizing(['111', '222'], array_column($next['A'], 'upc'));
    }

    public function test_deleted_parents_surface_as_tombstones(): void
    {
        $this->sku('KEEP');
        $this->sku('GONE');
        DB::table('pb_departments')->insert(['department_number' => '7', 'description' => 'DEPT 7']);
        DB::table('pb_price_groups')->insert(['price_group_number' => 'PG1', 'english_description' => 'PG', 'price' => '1.00']);
        $since = $this->currentRevision();

        Sku::findOrFail('GONE')->delete();                     // Eloquent (Filament DeleteAction)
        DB::table('pb_departments')->where('department_number', '7')->delete(); // query builder
        DB::table('pb_price_groups')->where('price_group_number', 'PG1')->delete();

        $deletions = collect($this->syncRun($since))->flatMap(fn ($p) => $p['deletions']);

        $this->assertEqualsCanonicalizing(
            [['pb_skus', 'GONE'], ['pb_departments', '7'], ['pb_price_groups', 'PG1']],
            $deletions->map(fn ($d) => [$d['entity'], $d['key']])->all(),
        );
        $deletions->each(fn ($d) => $this->assertGreaterThan($since, $d['revision']));
    }

    public function test_a_tombstone_superseded_by_a_recreated_row_is_omitted(): void
    {
        $this->sku('BACK');
        $since = $this->currentRevision();

        DB::table('pb_skus')->where('item_number', 'BACK')->delete();
        $this->sku('BACK', ['price' => '3.00']);

        $pages = $this->syncRun($since);

        $this->assertSame([], collect($pages)->flatMap(fn ($p) => $p['deletions'])->all());
        $this->assertSame(['BACK'], $this->entityKeys($pages, 'pb_skus', 'item_number'));
    }

    public function test_child_sets_are_complete_for_every_changed_parent(): void
    {
        $this->sku('A');
        $this->sku('B');
        $this->sku('UNTOUCHED');
        $this->upc('A', '111');
        $this->upc('A', '222');
        $this->upc('A', '333');
        $this->upc('UNTOUCHED', '999');
        DB::table('pb_sku_quantity_pricing')->insert(['item_number' => 'A', 'quantity' => 2, 'price' => '3.00']);
        $since = $this->currentRevision();

        // One UPC removed from A (Filament repeater delete), one moved A -> B
        // (SkuFromSharedUpcCreator re-parent).
        SkuUpc::where('upc', '111')->firstOrFail()->delete();
        SkuUpc::where('upc', '222')->firstOrFail()->update(['item_number' => 'B']);

        $pages = $this->syncRun($since);
        $upcSets = collect($pages)->reduce(fn ($c, $p) => $c + $p['child_sets']['pb_sku_upcs'], []);

        $this->assertEqualsCanonicalizing(['A', 'B'], array_keys($upcSets));
        $this->assertSame(['333'], array_column($upcSets['A'], 'upc'));
        $this->assertSame(['222'], array_column($upcSets['B'], 'upc'));
        $this->assertArrayNotHasKey('pb_sku_quantity_pricing', array_filter(end($pages)['child_sets']));

        // Every complete set row is the full row, not a diff.
        $this->assertSame(
            ['id', 'item_number', 'upc', 'revision'],
            array_keys($upcSets['A'][0]),
        );
    }

    public function test_removing_every_child_row_sends_an_empty_set(): void
    {
        $this->sku('A');
        $this->upc('A', '111');
        $since = $this->currentRevision();

        DB::table('pb_sku_upcs')->where('item_number', 'A')->delete();

        $response = $this->sync('changes', ['since' => $since])->assertOk();

        $this->assertSame([], $response->json('child_sets.pb_sku_upcs.A'));
        $this->assertStringContainsString('"pb_sku_upcs":{"A":[]}', $response->getContent());
    }

    public function test_child_sets_of_deleted_parents_are_not_sent(): void
    {
        $this->sku('A');
        $since = $this->currentRevision();
        $this->upc('A', '111');
        DB::table('pb_skus')->where('item_number', 'A')->delete();

        $response = $this->sync('changes', ['since' => $since])->assertOk();

        $this->assertSame([], (array) json_decode($response->getContent())->child_sets->pb_sku_upcs);
        $this->assertSame('A', $response->json('deletions.0.key'));
    }

    public function test_price_group_quantity_pricing_sets_are_keyed_by_price_group(): void
    {
        DB::table('pb_price_groups')->insert(['price_group_number' => '00042', 'english_description' => 'PG', 'price' => '1.00']);
        DB::table('pb_price_group_quantity_pricing')->insert([
            ['price_group_number' => '00042', 'quantity' => 2, 'price' => '1.80'],
            ['price_group_number' => '00042', 'quantity' => 3, 'price' => '2.50'],
        ]);

        $response = $this->sync('changes', ['since' => $this->baseRevision()])->assertOk();

        $this->assertSame(['1.80', '2.50'], array_column($response->json('child_sets.pb_price_group_quantity_pricing.00042'), 'price'));
    }

    public function test_null_columns_are_omitted_and_money_stays_a_decimal_string(): void
    {
        $this->sku('A', ['price' => '1.50', 'item_deposit' => '0.10', 'french_description' => null]);

        $row = $this->sync('changes', ['since' => $this->baseRevision()])->assertOk()->json('entities.pb_skus.0');

        $this->assertSame('1.50', $row['price']);
        $this->assertSame('0.10', $row['item_deposit']);
        $this->assertArrayNotHasKey('french_description', $row);
        $this->assertArrayNotHasKey('promo_code', $row);
        $this->assertNotContains(null, $row);
    }

    public function test_checksum_covers_the_exact_page_bytes(): void
    {
        $this->sku('A', ['english_description' => 'CAFÉ / CRÈME']);

        $response = $this->sync('changes', ['since' => $this->baseRevision()])->assertOk();
        $body = $response->getContent();

        $cut = strrpos($body, ',"checksum":"');
        $this->assertSame(hash('sha256', substr($body, 0, $cut).'}'), $response->json('checksum'));
        $this->assertSame($response->json('checksum'), $response->headers->get('X-Checksum-Sha256'));
    }

    public function test_response_shape(): void
    {
        $this->sync('changes', ['since' => $this->baseRevision()])->assertOk()->assertJsonStructure([
            'from_revision', 'to_revision', 'complete', 'next_cursor',
            'entities' => ['pb_departments', 'pb_price_groups', 'pb_skus'],
            'child_sets' => ['pb_sku_upcs', 'pb_sku_quantity_pricing', 'pb_sku_linked_skus', 'pb_sku_linkable_skus', 'pb_price_group_quantity_pricing'],
            'deletions',
            'checksum',
        ]);
    }

    public function test_limit_defaults_to_500_and_is_capped(): void
    {
        $rows = [];
        foreach (range(1, 1005) as $i) {
            $rows[] = ['item_number' => sprintf('S%05d', $i), 'english_description' => 'X', 'price' => '1.00', 'department_number' => '1'];
        }
        DB::table('pb_skus')->insert($rows);

        $this->assertCount(500, $this->sync('changes', ['since' => $this->baseRevision()])->json('entities.pb_skus'));
        $this->assertCount(1000, $this->sync('changes', ['since' => $this->baseRevision(), 'limit' => 50000])->json('entities.pb_skus'));
        $this->assertCount(3, $this->sync('changes', ['since' => $this->baseRevision(), 'limit' => 3])->json('entities.pb_skus'));
    }

    public function test_tampered_expired_or_foreign_cursors_are_rejected(): void
    {
        $this->sku('A');
        $this->sku('B');
        $cursor = $this->sync('changes', ['since' => $this->baseRevision(), 'limit' => 1])->json('next_cursor');

        $this->sync('changes', ['cursor' => $cursor.'x'])->assertStatus(400);
        $this->sync('changes', ['cursor' => 'not-a-cursor'])->assertStatus(400);

        [, $otherToken] = $this->makeTerminal('REG02');
        $this->sync('changes', ['cursor' => $cursor], token: $otherToken)->assertStatus(400);

        $this->travel(2)->hours();
        $this->sync('changes', ['cursor' => $cursor])->assertStatus(400);
    }

    public function test_invalid_since_is_rejected(): void
    {
        $this->sync('changes')->assertStatus(422);
        $this->sync('changes', ['since' => -1])->assertStatus(422);
        $this->sync('changes', ['since' => 'abc'])->assertStatus(422);
        $this->sync('changes', ['since' => $this->currentRevision() + 10])
            ->assertStatus(409)->assertJson(['error' => 'snapshot_required']);
    }

    public function test_completing_a_run_records_last_revision_synced(): void
    {
        $this->sku('A');

        $pages = $this->syncRun($this->baseRevision());

        $this->assertSame(end($pages)['to_revision'], $this->terminal->fresh()->last_revision_synced);
    }

    public function test_bypassing_write_paths_are_stamped(): void
    {
        // Mirrors ImportPricebookJob (bulk DB::table insert) and ModifierQueue
        // (mass Sku::whereIn()->update()), neither of which fires model events.
        DB::table('pb_skus')->insert([
            ['item_number' => 'M1', 'english_description' => 'X', 'price' => '1.00', 'department_number' => '1'],
            ['item_number' => 'M2', 'english_description' => 'X', 'price' => '1.00', 'department_number' => '1'],
        ]);
        $since = $this->currentRevision();

        Sku::whereIn('item_number', ['M1', 'M2'])->update(['price' => '2.50']);

        $this->assertSame(0, DB::table('pb_skus')->whereNull('revision')->count());
        $this->assertEqualsCanonicalizing(['M1', 'M2'], $this->entityKeys($this->syncRun($since), 'pb_skus', 'item_number'));
    }
}

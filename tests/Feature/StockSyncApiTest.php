<?php

namespace Tests\Feature;

use App\Enums\StockEntryType;
use App\Livewire\StockPanel;
use App\Models\Pricebook\Sku;
use App\Models\Stock\StockEntry;
use App\Models\Stock\StockLevel;
use App\Models\Stock\StockSyncState;
use App\Models\User;
use App\Services\Stock\StockOnHand;
use App\Services\Stock\StockRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\PosSync\InteractsWithPosSync;
use Tests\TestCase;

class StockSyncApiTest extends TestCase
{
    use InteractsWithPosSync, RefreshDatabase;

    private const ITEM = '0000000009511';

    private User $admin;

    protected function setUp(): void
    {
        $this->requireMysqlTestDatabase();
        parent::setUp();
        $this->setUpTerminal();
        $this->sku(self::ITEM, ['english_description' => 'Pepsi 2L']);

        Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['name' => 'Ash']);
        $this->admin->assignRole('admin');
        app(StockRecorder::class)->setTracking(self::ITEM, true, $this->admin);
    }

    private function allow(): void
    {
        $this->artisan('stock:sync-allow', ['code' => 'REG01'])->assertSuccessful();
    }

    private function enter(StockEntryType $type, int $quantity): StockEntry
    {
        return app(StockRecorder::class)->record(Sku::query()->find(self::ITEM), $type, $quantity, $this->admin, (string) Str::ulid());
    }

    private function sendLevel(?int $onHand, int $through, int $request = 0, bool $missing = false)
    {
        return $this->withToken($this->token)->putJson('/api/pos/sync/stock/levels', [
            'request' => $request, 'through_entry_id' => $through, 'as_of' => now()->toIso8601ZuluString(),
            'levels' => [['item_number' => self::ITEM, 'on_hand' => $onHand, 'sales_missing' => $missing]],
        ]);
    }

    private function onHand(): ?int
    {
        return app(StockOnHand::class)->for(self::ITEM);
    }

    public function test_only_an_allowed_terminal_can_use_stock_sync(): void
    {
        $this->getJson('/api/pos/sync/stock/status')->assertUnauthorized();
        $this->sync('stock/status')->assertForbidden()->assertJson(['error' => 'stock_sync_not_allowed']);
        $this->sendLevel(5, 0)->assertForbidden();
        $this->sync('head')->assertOk();

        $this->allow();
        $this->sync('stock/status')->assertOk()->assertExactJson(['request' => 0, 'waiting' => false]);

        $this->artisan('stock:sync-allow', ['code' => 'REG01', '--revoke' => true])->assertSuccessful();
        $this->sync('stock/status')->assertForbidden();
        $this->artisan('stock:sync-allow', ['code' => 'NOPE'])->assertFailed();
    }

    public function test_entries_are_listed_after_an_id_with_undo_links_and_the_items(): void
    {
        $this->allow();
        $count = $this->enter(StockEntryType::Count, 10);
        $receive = $this->enter(StockEntryType::Receive, 5);
        app(StockRecorder::class)->undo($receive, $this->admin);

        $this->sync('stock/entries', ['after' => 0])->assertOk()
            ->assertJsonPath('items.0.item_number', self::ITEM)
            ->assertJsonPath('items.0.item_name', 'Pepsi 2L')
            ->assertJsonPath('items.0.is_tracked', true)
            ->assertJsonCount(3, 'entries')
            ->assertJsonPath('entries.0.ulid', $count->ulid)
            ->assertJsonPath('entries.2.type', 'undo')
            ->assertJsonPath('entries.2.undoes_ulid', $receive->ulid)
            ->assertJsonPath('complete', true);

        $this->sync('stock/entries', ['after' => $count->id])->assertJsonCount(2, 'entries');
        $this->sync('stock/entries')->assertUnprocessable();
    }

    public function test_long_lists_come_in_pages(): void
    {
        $this->allow();
        $row = $this->enter(StockEntryType::Receive, 1)->getAttributes();
        unset($row['id']);
        StockEntry::query()->insert(array_map(fn () => ['ulid' => (string) Str::ulid()] + $row, range(1, 500)));

        $page = $this->sync('stock/entries', ['after' => 0])->assertJsonCount(500, 'entries')->assertJsonPath('complete', false);
        $this->sync('stock/entries', ['after' => $page->json('entries.499.id')])->assertJsonCount(1, 'entries')->assertJsonPath('complete', true);
    }

    public function test_saving_levels_touches_no_pricebook_data(): void
    {
        $this->allow();
        $revision = $this->currentRevision();

        $this->sendLevel(12, 0)->assertOk();
        $this->sendLevel(11, 0)->assertOk();

        $this->assertSame(1, StockLevel::query()->count());
        $this->assertSame(11, StockLevel::query()->sole()->on_hand);
        $this->assertSame($revision, $this->currentRevision());
    }

    public function test_the_number_includes_entries_made_since_the_last_sync(): void
    {
        $this->allow();
        $this->assertNull($this->onHand());

        $this->enter(StockEntryType::Count, 10);
        $synced = $this->enter(StockEntryType::Receive, 6);
        $this->assertSame(16, $this->onHand());

        $this->sendLevel(13, $synced->id); // 3 sold
        $this->assertSame(13, $this->onHand());

        $this->enter(StockEntryType::Receive, 5);
        $waste = $this->enter(StockEntryType::Waste, 2);
        $this->assertSame(16, $this->onHand());

        app(StockRecorder::class)->undo($waste, $this->admin);
        $this->assertSame(18, $this->onHand());

        app(StockRecorder::class)->undo($synced, $this->admin);
        $this->assertSame(12, $this->onHand());

        $this->enter(StockEntryType::Count, 9);
        $this->assertSame(9, $this->onHand());
    }

    public function test_undoing_an_entry_a_later_count_covers_changes_nothing(): void
    {
        $this->allow();
        $receive = $this->enter(StockEntryType::Receive, 6);
        $count = $this->enter(StockEntryType::Count, 10);
        $this->sendLevel(10, $count->id);

        app(StockRecorder::class)->undo($receive, $this->admin);
        $this->assertSame(10, $this->onHand());

        // An undone count needs the dashboard: it knows what sold since the older one.
        app(StockRecorder::class)->undo($count, $this->admin);
        $this->assertNull($this->onHand());
    }

    public function test_sync_now_waits_until_the_dashboard_finishes_it(): void
    {
        $this->allow();
        $this->enter(StockEntryType::Count, 10);
        $panel = Livewire::actingAs($this->admin)->test(StockPanel::class, ['itemNumber' => self::ITEM])
            ->assertSee('Sync now')
            ->call('requestSync')->assertNotified('Sync requested')
            ->call('requestSync')
            ->assertSee('Waiting for the dashboard');

        $this->sync('stock/status')->assertExactJson(['request' => 1, 'waiting' => true]);

        // A run that started before the request leaves it waiting.
        $this->sendLevel(10, 1, request: 0);
        $this->assertTrue(StockSyncState::current()->isWaiting());

        $this->sendLevel(8, StockEntry::query()->max('id'), request: 1, missing: true);
        $this->sync('stock/status')->assertExactJson(['request' => 1, 'waiting' => false]);
        $panel->call('$refresh')->assertSee('Sales taken off')->assertSee('Some sales are missing');
    }

    public function test_staff_see_the_number_but_cannot_request_a_sync(): void
    {
        Permission::firstOrCreate(['name' => 'view_find_products']);
        $staff = User::factory()->create();
        $staff->givePermissionTo('view_find_products');
        $this->enter(StockEntryType::Count, 10);

        Livewire::actingAs($staff)->test(StockPanel::class, ['itemNumber' => self::ITEM])
            ->assertSee('In stock')
            ->assertDontSee('Sync now')
            ->call('requestSync')->assertForbidden();
    }

    public function test_turning_tracking_back_on_asks_for_a_new_count(): void
    {
        $this->enter(StockEntryType::Count, 10);
        $this->travel(1)->hours();
        app(StockRecorder::class)->setTracking(self::ITEM, false, $this->admin);
        app(StockRecorder::class)->setTracking(self::ITEM, true, $this->admin);

        Livewire::actingAs($this->admin)->test(StockPanel::class, ['itemNumber' => self::ITEM])
            ->assertSee('Not counted yet')
            ->assertDontSee('In stock');
    }
}

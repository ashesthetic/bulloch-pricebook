<?php

namespace Tests\Feature;

use App\Enums\StockEntryType;
use App\Filament\Pages\FindProducts;
use App\Filament\Resources\SkuResource\Pages\EditSku;
use App\Livewire\StockPanel;
use App\Models\Pricebook\Sku;
use App\Models\Pricebook\SkuUpc;
use App\Models\Stock\StockEntry;
use App\Models\Stock\StockItem;
use App\Models\User;
use App\Services\Stock\StockRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\PosSync\InteractsWithPosSync;
use Tests\TestCase;

/** Needs MySQL, as the migrations do: DB_CONNECTION=mysql DB_DATABASE=pricebook_sync_test php artisan test */
class StockPanelTest extends TestCase
{
    use InteractsWithPosSync;
    use RefreshDatabase;

    private const ITEM = '0000000009511';

    private const UPC = '0006900001234';

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        $this->requireMysqlTestDatabase();
        parent::setUp();

        Permission::firstOrCreate(['name' => 'view_find_products']);
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'staff']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->staff = $this->staffMember();

        $this->sku(self::ITEM, ['english_description' => 'Pepsi 2L']);
        $this->upc(self::ITEM, self::UPC);
    }

    private function staffMember(): User
    {
        $user = User::factory()->create();
        $user->assignRole('staff');
        $user->givePermissionTo('view_find_products');

        return $user;
    }

    private function track(): void
    {
        app(StockRecorder::class)->setTracking(self::ITEM, true, $this->admin);
    }

    private function panel(User $user): Testable
    {
        return Livewire::actingAs($user)->test(StockPanel::class, ['itemNumber' => self::ITEM, 'upc' => self::UPC]);
    }

    public function test_an_admin_switches_tracking_on_and_off_and_entries_are_kept(): void
    {
        $panel = $this->panel($this->admin)->assertSee('Track stock')->call('setTracking', true)->assertSee('Not counted yet');
        $this->assertTrue(StockItem::isTracked(self::ITEM));

        $panel->set('quantity', '4')->call('save')->assertDontSee('Not counted yet');
        $panel->call('setTracking', false)->assertSee('Track stock');

        $this->assertFalse(StockItem::isTracked(self::ITEM));
        $this->assertSame(1, StockItem::query()->count());
        $this->assertSame(1, StockEntry::query()->count());
    }

    public function test_staff_cannot_switch_tracking_and_see_nothing_until_it_is_on(): void
    {
        $this->panel($this->staff)->assertDontSee('Track stock')->assertDontSee('Receive')
            ->call('setTracking', true)->assertForbidden();
        $this->assertSame(0, StockItem::query()->count());

        $this->track();
        $this->panel($this->staff)->assertSee('Receive')->assertDontSee('Stop tracking');
    }

    public function test_someone_without_find_products_access_is_refused(): void
    {
        $user = User::factory()->create();
        $user->assignRole('staff');
        $this->track();

        $this->panel($user)->assertForbidden();
    }

    public function test_access_taken_away_after_the_page_loaded_stops_a_save(): void
    {
        $this->track();
        $panel = $this->panel($this->staff)->set('quantity', '5');
        $this->staff->revokePermissionTo('view_find_products');

        $panel->call('save')->assertForbidden();
        $this->assertSame(0, StockEntry::query()->count());
    }

    public function test_staff_receive_count_and_waste(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->track();
        $panel = $this->panel($this->staff);

        foreach (['receive' => 5, 'count' => 0, 'waste' => 2] as $type => $quantity) {
            $panel->set('type', $type)->set('quantity', (string) $quantity)->call('save')->assertHasNoErrors()->assertSet('quantity', '');
        }

        $this->assertSame(
            [['receive', 5], ['count', 0], ['waste', 2]],
            StockEntry::query()->orderBy('id')->get()->map(fn ($e) => [$e->type->value, $e->quantity])->all(),
        );

        $entry = StockEntry::query()->first();
        $this->assertSame([self::ITEM, 'Pepsi 2L', self::UPC, $this->staff->id, $this->staff->name],
            [$entry->item_number, $entry->item_name, $entry->upc, $entry->user_id, $entry->user_name]);
        $this->assertTrue($entry->occurred_at->equalTo(now()));
    }

    public function test_bad_quantities_and_types_are_refused(): void
    {
        $this->track();
        $panel = $this->panel($this->staff);

        // The last one is a barcode scanned into the box.
        foreach (['', '0', '-1', '1.5', 'abc', '069000012345'] as $bad) {
            $panel->set('type', 'receive')->set('quantity', $bad)->call('save')->assertHasErrors('quantity');
        }

        $panel->set('type', 'waste')->set('quantity', '0')->call('save')->assertHasErrors('quantity');
        $panel->set('type', 'undo')->set('quantity', '1')->call('save')->assertStatus(422);
        $this->assertSame(0, StockEntry::query()->count());
    }

    public function test_the_same_form_sent_twice_saves_once(): void
    {
        $this->track();
        $sku = Sku::query()->findOrFail(self::ITEM);
        $recorder = app(StockRecorder::class);
        $ulid = '01JG0000000000000000000000';

        $first = $recorder->record($sku, StockEntryType::Receive, 5, $this->staff, $ulid);
        $again = $recorder->record($sku, StockEntryType::Receive, 5, $this->staff, $ulid);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, StockEntry::query()->count());
    }

    public function test_nothing_is_saved_once_tracking_is_off(): void
    {
        $this->track();
        $panel = $this->panel($this->staff)->set('quantity', '5');
        app(StockRecorder::class)->setTracking(self::ITEM, false, $this->admin);

        $panel->call('save')->assertNotified('Not saved');
        $this->assertSame(0, StockEntry::query()->count());
    }

    public function test_undo_adds_an_entry_and_only_works_once(): void
    {
        $this->track();
        $panel = $this->panel($this->staff)->set('quantity', '50')->call('save');
        $entry = StockEntry::query()->firstOrFail();

        $panel->call('undo', $entry->id)->assertSee('Undone by');
        $panel->call('undo', $entry->id)->assertForbidden();
        app(StockRecorder::class)->undo($entry, $this->admin);

        $this->assertSame(['receive', 'undo'], DB::table('stock_entries')->orderBy('id')->pluck('type')->all());
        $this->assertSame(50, $entry->fresh()->quantity);
    }

    public function test_staff_undo_only_their_own_entries_and_admins_undo_any(): void
    {
        $this->track();
        $this->panel($this->staff)->set('quantity', '5')->call('save');
        $entry = StockEntry::query()->firstOrFail();

        $this->panel($this->staffMember())->call('undo', $entry->id)->assertForbidden();
        $this->panel($this->admin)->call('undo', $entry->id)->assertOk();
        $this->assertNotNull($entry->fresh()->undoneBy);
    }

    public function test_entries_cannot_be_edited_or_deleted(): void
    {
        $this->track();
        $this->panel($this->staff)->set('quantity', '5')->call('save');
        $entry = StockEntry::query()->firstOrFail();

        try {
            $entry->update(['quantity' => 6]);
            $this->fail('The edit went through.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $entry->delete();
    }

    public function test_stock_never_moves_the_pos_sync_and_survives_an_emptied_pricebook(): void
    {
        $revision = $this->currentRevision();

        $this->track();
        $panel = $this->panel($this->staff)->set('quantity', '5')->call('save');
        $panel->call('undo', StockEntry::query()->firstOrFail()->id);
        $this->assertSame($revision, $this->currentRevision());

        // What a pricebook import does first; stock has no foreign key to it.
        DB::table('pb_sku_upcs')->delete();
        DB::table('pb_skus')->delete();
        $this->assertTrue(StockItem::isTracked(self::ITEM));
        $this->assertSame(2, StockEntry::query()->count());
    }

    public function test_find_products_shows_the_panel_and_warns_about_shared_barcodes(): void
    {
        SkuUpc::query()->create(['item_number' => self::ITEM, 'upc' => '0006900005678']);

        Livewire::actingAs($this->admin)->test(FindProducts::class)
            ->assertDontSeeLivewire(StockPanel::class)
            ->set('upc', '69000012340')
            ->call('searchByUpc')
            ->assertSet('product.item_number', self::ITEM)
            ->assertSeeLivewire(StockPanel::class)
            ->assertSee('2 barcodes share this product');
    }

    public function test_an_admin_switches_tracking_on_the_edit_page_without_saving_the_product(): void
    {
        $revision = $this->currentRevision();

        $page = Livewire::actingAs($this->admin)->test(EditSku::class, ['record' => self::ITEM])
            ->set('data.english_description', 'Unsaved name')
            ->assertActionHasLabel('toggleStockTracking', 'Track stock')
            ->callAction('toggleStockTracking')
            ->assertNotified('Stock tracking is on')
            ->assertSet('data.english_description', 'Unsaved name')
            ->assertActionHasLabel('toggleStockTracking', 'Stop tracking stock');
        $this->assertTrue(StockItem::isTracked(self::ITEM));

        $page->callAction('toggleStockTracking')->assertNotified('Stock tracking is off');
        $this->assertFalse(StockItem::isTracked(self::ITEM));
        $this->assertSame($revision, $this->currentRevision());
        $this->assertSame('Pepsi 2L', Sku::query()->find(self::ITEM)->english_description);
    }

    public function test_staff_who_can_edit_products_do_not_get_the_switch(): void
    {
        foreach (['view_skus', 'edit_skus'] as $name) {
            Permission::firstOrCreate(['name' => $name]);
            $this->staff->givePermissionTo($name);
        }

        Livewire::actingAs($this->staff)->test(EditSku::class, ['record' => self::ITEM])
            ->assertOk()
            ->assertActionHidden('toggleStockTracking');
    }
}

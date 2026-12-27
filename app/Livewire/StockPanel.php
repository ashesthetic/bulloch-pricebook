<?php

namespace App\Livewire;

use App\Enums\StockEntryType;
use App\Filament\Pages\FindProducts;
use App\Models\Pricebook\Sku;
use App\Models\Stock\StockEntry;
use App\Models\Stock\StockItem;
use App\Models\Stock\StockLevel;
use App\Models\Stock\StockSyncState;
use App\Models\User;
use App\Services\Stock\StockOnHand;
use App\Services\Stock\StockRecorder;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Stock controls for the product found on Find Products. A component of its
 * own, so the page's scanning and lookup code is untouched.
 *
 * Admins switch tracking on or off. Anyone who can use Find Products can
 * receive, count and waste; they can undo their own entries, admins anyone's.
 */
class StockPanel extends Component
{
    private const RECENT = 5;

    #[Locked]
    public string $itemNumber;

    #[Locked]
    public ?string $upc = null;

    /** Identifies this form's entry; replaced only after it is saved. */
    #[Locked]
    public string $entryUlid = '';

    public string $type = 'receive';

    public string $quantity = '';

    public function mount(string $itemNumber, ?string $upc = null): void
    {
        $this->authorizeUse();

        $this->itemNumber = $itemNumber;
        $this->upc = $upc;
        $this->entryUlid = (string) Str::ulid();
    }

    public function setTracking(bool $tracked, StockRecorder $recorder): void
    {
        abort_unless($this->isAdmin(), 403);

        $sku = Sku::query()->findOrFail($this->itemNumber);
        $recorder->setTracking($sku->item_number, $tracked, $this->user());
        $this->resetValidation();

        if ($tracked) {
            // Without a first count there is nothing to add to or sell from.
            $this->type = StockEntryType::Count->value;
        }

        Notification::make()
            ->title($tracked ? 'Stock tracking is on' : 'Stock tracking is off')
            ->body($tracked ? 'Count the product now to set its starting stock.' : 'Past entries are kept.')
            ->success()
            ->send();
    }

    public function save(StockRecorder $recorder): void
    {
        $this->authorizeUse();

        $type = StockEntryType::tryFrom($this->type);
        abort_unless($type !== null && in_array($type, StockEntryType::enterable(), true), 422);

        $this->quantity = trim($this->quantity);
        $this->validate(
            ['quantity' => ['required', 'integer', 'min:'.$type->minimum(), 'max:'.StockRecorder::MAX_QUANTITY]],
            [
                'quantity.required' => 'Enter a quantity.',
                'quantity.integer' => 'Enter a whole number.',
                'quantity.min' => 'Enter '.$type->minimum().' or more.',
                'quantity.max' => 'That’s too many. Check that a barcode wasn’t scanned into this box.',
            ],
        );

        $sku = Sku::query()->find($this->itemNumber);

        if ($sku === null || ! StockItem::isTracked($this->itemNumber)) {
            Notification::make()
                ->title('Not saved')
                ->body($sku === null ? 'This product no longer exists.' : 'Stock tracking was turned off for this product.')
                ->danger()
                ->send();

            return;
        }

        $entry = $recorder->record($sku, $type, (int) $this->quantity, $this->user(), $this->entryUlid, $this->upc);

        $this->quantity = '';
        $this->type = StockEntryType::Receive->value;
        $this->entryUlid = (string) Str::ulid();

        Notification::make()
            ->title($entry->type->describe($entry->quantity))
            ->body($entry->item_name)
            ->success()
            ->send();
    }

    public function undo(int $entryId, StockRecorder $recorder): void
    {
        $this->authorizeUse();

        $entry = StockEntry::query()->where('item_number', $this->itemNumber)->findOrFail($entryId);
        abort_unless($this->canUndo($entry), 403);

        $recorder->undo($entry, $this->user());

        Notification::make()
            ->title('Entry undone')
            ->body($entry->type->describe($entry->quantity))
            ->success()
            ->send();
    }

    /** Asks the dashboard, which makes every connection, to sync in the next minute. */
    public function requestSync(): void
    {
        abort_unless($this->isAdmin(), 403);

        StockSyncState::request($this->user());

        Notification::make()
            ->title('Sync requested')
            ->body('The dashboard picks it up within a minute or two.')
            ->success()
            ->send();
    }

    public function render(StockOnHand $stock): View
    {
        $item = StockItem::query()->where('item_number', $this->itemNumber)->where('is_tracked', true)->first();
        $tracked = $item !== null;

        return view('livewire.stock-panel', [
            'tracked' => $tracked,
            'isAdmin' => $this->isAdmin(),
            'selected' => StockEntryType::tryFrom($this->type) ?? StockEntryType::Receive,
            'sharedBarcodes' => $this->isAdmin() || $tracked
                ? (int) Sku::query()->withCount('upcs')->find($this->itemNumber)?->upcs_count
                : 0,
            'entries' => $tracked
                ? StockEntry::query()
                    ->with('undoneBy')
                    ->where('item_number', $this->itemNumber)
                    ->where('type', '!=', StockEntryType::Undo->value)
                    ->latest('id')
                    ->limit(self::RECENT)
                    ->get()
                : collect(),
            'onHand' => $tracked ? $stock->for($this->itemNumber) : null,
            'level' => $tracked ? StockLevel::query()->where('item_number', $this->itemNumber)->first() : null,
            'syncWaiting' => $tracked && StockSyncState::current()->isWaiting(),
            // A count from before tracking was last turned on is out of date.
            'counted' => $tracked && StockEntry::query()
                ->where('item_number', $this->itemNumber)
                ->where('type', StockEntryType::Count->value)
                ->when($item?->tracked_since, fn ($query, $since) => $query->where('occurred_at', '>=', $since))
                ->whereDoesntHave('undoneBy')
                ->exists(),
        ]);
    }

    public function canUndo(StockEntry $entry): bool
    {
        return $entry->type !== StockEntryType::Undo
            && $entry->undoneBy === null
            && ($this->isAdmin() || $entry->user_id === $this->user()->id);
    }

    private function authorizeUse(): void
    {
        abort_unless(FindProducts::canAccess(), 403);
    }

    private function isAdmin(): bool
    {
        return (bool) auth()->user()?->hasRole(['super_admin', 'admin']);
    }

    private function user(): User
    {
        return auth()->user() ?? abort(403);
    }
}

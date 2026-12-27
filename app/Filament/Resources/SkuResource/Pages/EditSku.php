<?php

namespace App\Filament\Resources\SkuResource\Pages;

use App\Filament\Resources\SkuResource;
use App\Models\Stock\StockItem;
use App\Services\Stock\StockRecorder;
use App\Support\UpcBarcode;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class EditSku extends EditRecord
{
    protected static string $resource = SkuResource::class;

    public ?string $activeScanToken = null;

    public ?string $activeScanUrl = null;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('scan-barcode')
                ->label('Scan Barcode')
                ->icon('heroicon-o-camera')
                ->color('gray')
                ->mountUsing(fn () => $this->generateScanToken())
                ->modalContent(fn () => view('filament.scan.qr-modal', [
                    'qrSvg' => QrCode::size(200)->generate($this->activeScanUrl),
                    'scanUrl' => $this->activeScanUrl,
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cancel')
                ->action(fn () => null),
            $this->stockTrackingAction(),
            Actions\DeleteAction::make(),
        ];
    }

    /**
     * The same switch as the Stock box on Find Products. It saves on its own,
     * to the stock tables only, so the product isn't saved or re-synced.
     */
    private function stockTrackingAction(): Actions\Action
    {
        $tracked = fn (): bool => StockItem::isTracked($this->getRecord()->item_number);

        return Actions\Action::make('toggleStockTracking')
            ->label(fn (): string => $tracked() ? 'Stop tracking stock' : 'Track stock')
            ->icon('heroicon-o-archive-box')
            ->color(fn (): string => $tracked() ? 'gray' : 'primary')
            ->visible(fn (): bool => (bool) auth()->user()?->hasRole(['super_admin', 'admin']))
            ->requiresConfirmation()
            ->modalHeading(fn (): string => $tracked() ? 'Stop tracking stock?' : 'Track stock for this product?')
            ->modalDescription(function () use ($tracked): string {
                if ($tracked()) {
                    return 'Past stock entries are kept.';
                }

                $barcodes = $this->getRecord()->upcs()->count();

                return $barcodes > 1
                    ? "{$barcodes} barcodes share this product, so their stock is counted together. The register doesn’t say which one was sold."
                    : 'Staff will be able to receive, count and waste it on Find Products.';
            })
            ->modalSubmitActionLabel(fn (): string => $tracked() ? 'Stop tracking' : 'Track stock')
            ->action(function (StockRecorder $recorder) use ($tracked): void {
                $turnOn = ! $tracked();
                $recorder->setTracking($this->getRecord()->item_number, $turnOn, auth()->user());

                Notification::make()
                    ->title($turnOn ? 'Stock tracking is on' : 'Stock tracking is off')
                    ->body($turnOn ? 'Count it on Find Products to set its starting stock.' : 'Past entries are kept.')
                    ->success()
                    ->send();
            });
    }

    public function generateScanToken(): void
    {
        $token = (string) Str::uuid();
        Cache::put("scan:{$token}", '', now()->addMinutes(5));
        $this->activeScanToken = $token;
        $this->activeScanUrl = rtrim(config('app.scan_url'), '/') . '/scan/' . $token;
        $this->dispatch('scan-ready');
    }

    public function checkScanToken(): void
    {
        if (! $this->activeScanToken) {
            return;
        }

        $upc = Cache::get("scan:{$this->activeScanToken}");

        if ($upc === null || $upc === '') {
            return;
        }

        $this->addUpc($upc);

        Cache::forget("scan:{$this->activeScanToken}");
        $this->activeScanToken = null;

        $this->dispatch('close-modal', id: 'scan-barcode');
    }

    #[On('barcode-detected')]
    public function handleBarcodeDetected(string $upc): void
    {
        if (! $this->activeScanToken) {
            return;
        }

        if ($this->addUpc($upc)) {
            $this->activeScanToken = null;
            $this->dispatch('close-modal', id: 'scan-barcode');
        }
    }

    private function addUpc(string $rawUpc): bool
    {
        $normalized = UpcBarcode::normalizeStoredPayload($rawUpc, stripCheckDigit: true);

        if ($normalized === null) {
            return false;
        }

        $upcs = $this->data['upcs'] ?? [];

        foreach ($upcs as $entry) {
            if (($entry['upc'] ?? '') === $normalized) {
                Notification::make()
                    ->title('UPC already added')
                    ->body("{$normalized} is already in the UPC list.")
                    ->warning()
                    ->send();

                return false;
            }
        }

        $upcs[(string) Str::uuid()] = ['upc' => $normalized];
        $this->data = array_merge($this->data, ['upcs' => $upcs]);

        return true;
    }
}

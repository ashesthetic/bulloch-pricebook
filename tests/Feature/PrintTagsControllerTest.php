<?php

namespace Tests\Feature;

use App\Models\Pricebook\PriceGroup;
use App\Models\Pricebook\PriceGroupQuantityPricing;
use App\Models\Pricebook\Sku;
use App\Models\Pricebook\SkuUpc;
use App\Models\PrintQueueItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrintTagsControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
    }

    public function test_price_group_price_and_single_deal_are_shown(): void
    {
        $this->priceGroup('0000000000501', 3.99, [[2, 6.00]]);
        $item = $this->queueSku('0000000000001', 'CELSIUS 355ML', 4.49, '0000000000501', '06789012345');

        $html = $this->preview([$item->id]);

        $this->assertStringContainsString('$3.99', $html);
        $this->assertStringNotContainsString('$4.49', $html);
        $this->assertStringContainsString('2 for $6.00', $html);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html);
    }

    public function test_multiple_deal_tiers_are_shown_compactly_in_quantity_order(): void
    {
        $this->priceGroup('100203980254', 3.49, [[3, 8.00], [2, 6.00]]);
        $item = $this->queueSku('0000000000002', 'MULTI DEAL', 3.49, '100203980254', '06789012346');

        $html = $this->preview([$item->id]);

        $this->assertStringContainsString('2/$6.00 3/$8.00', $html);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html);
    }

    public function test_sku_without_price_group_uses_its_own_price_and_no_deal(): void
    {
        $item = $this->queueSku('0000000000003', 'PLAIN ITEM', 2.29, null, '06789012347');

        $html = $this->preview([$item->id]);

        $this->assertStringContainsString('$2.29', $html);
        $this->assertStringNotContainsString('class="tag-deal"', $html);
        $this->assertStringContainsString('data:image/svg+xml;base64,', $html);
    }

    public function test_price_group_without_tiers_uses_group_price_and_no_deal(): void
    {
        $this->priceGroup('0000000000005', 1.99, []);
        $item = $this->queueSku('0000000000004', 'CHOCO BAR', 2.50, '0000000000005', '06789012348');

        $html = $this->preview([$item->id]);

        $this->assertStringContainsString('$1.99', $html);
        $this->assertStringNotContainsString('$2.50', $html);
        $this->assertStringNotContainsString('class="tag-deal"', $html);
    }

    public function test_missing_price_group_row_falls_back_to_sku_price(): void
    {
        $item = $this->queueSku('0000000000005', 'ORPHAN GROUP', 5.55, '9999999999999', '06789012349');

        $html = $this->preview([$item->id]);

        $this->assertStringContainsString('$5.55', $html);
        $this->assertStringNotContainsString('class="tag-deal"', $html);
    }

    public function test_pdf_export_still_downloads(): void
    {
        $this->priceGroup('0000000000501', 3.99, [[2, 6.00]]);
        $item = $this->queueSku('0000000000001', 'CELSIUS 355ML', 4.49, '0000000000501', '06789012345');

        $response = $this->actingAs($this->user)
            ->get('/print/price-tags?ids='.$item->id);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('content-type'));
    }

    /** @param array<int, array{0:int, 1:float}> $tiers */
    private function priceGroup(string $number, float $price, array $tiers): void
    {
        PriceGroup::query()->create([
            'price_group_number' => $number,
            'english_description' => 'Group '.$number,
            'price' => $price,
        ]);

        foreach ($tiers as [$quantity, $tierPrice]) {
            PriceGroupQuantityPricing::query()->create([
                'price_group_number' => $number,
                'quantity' => $quantity,
                'price' => $tierPrice,
            ]);
        }
    }

    private function queueSku(string $itemNumber, string $name, float $price, ?string $group, string $upc): PrintQueueItem
    {
        Sku::query()->create([
            'item_number' => $itemNumber,
            'english_description' => $name,
            'price' => $price,
            'department_number' => '10',
            'price_group_number' => $group,
        ]);

        SkuUpc::query()->create(['item_number' => $itemNumber, 'upc' => $upc]);

        return PrintQueueItem::query()->create([
            'user_id' => $this->user->id,
            'item_number' => $itemNumber,
            'copies' => 1,
        ]);
    }

    /** @param array<int> $ids */
    private function preview(array $ids): string
    {
        $response = $this->actingAs($this->user)
            ->get('/print/price-tags?preview=1&ids='.implode(',', $ids));

        $response->assertOk();

        return $response->getContent();
    }
}

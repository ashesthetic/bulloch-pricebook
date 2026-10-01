<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Synthetic pricebook sized above the live store (~9.7k SKUs / ~10.4k UPCs)
 * for POS sync benchmarking. NOT part of DatabaseSeeder; never run against
 * production. Idempotent (insertOrIgnore), inserts in 500-row batches like
 * ImportPricebookJob.
 */
class PosSyncBenchmarkSeeder extends Seeder
{
    public const SKUS = 12000;

    public const UPCS = 13500;

    public const DEPARTMENTS = 50;

    public const PRICE_GROUPS = 200;

    private const BATCH = 500;

    public function run(): void
    {
        $this->insert('pb_departments', self::DEPARTMENTS, fn ($i) => [
            'department_number' => (string) $i,
            'description' => "DEPT {$i}",
            'shift_report_flag' => $i % 2,
            'sales_summary_report' => 1,
        ]);

        $this->insert('pb_price_groups', self::PRICE_GROUPS, fn ($i) => [
            'price_group_number' => sprintf('%05d', $i),
            'english_description' => "PRICE GROUP {$i}",
            'price' => sprintf('%.2f', 1 + ($i % 50) / 4),
        ]);

        $this->insert('pb_price_group_quantity_pricing', self::PRICE_GROUPS * 2, fn ($i) => [
            'price_group_number' => sprintf('%05d', intdiv($i - 1, 2) + 1),
            'quantity' => 2 + ($i % 2),
            'price' => sprintf('%.2f', 3 + ($i % 40) / 4),
        ]);

        $this->insert('pb_skus', self::SKUS, fn ($i) => [
            'item_number' => $this->item($i),
            'english_description' => substr("BENCH ITEM {$i}", 0, 18),
            'french_description' => $i % 3 === 0 ? substr("ARTICLE {$i}", 0, 18) : null,
            'price' => sprintf('%.2f', ($i % 2000) / 100 + 0.99),
            'department_number' => (string) (($i % self::DEPARTMENTS) + 1),
            'price_group_number' => $i % 10 === 0 ? sprintf('%05d', ($i % self::PRICE_GROUPS) + 1) : null,
            'item_deposit' => $i % 7 === 0 ? '0.10' : null,
            'tax1' => 1,
            'tax2' => $i % 2,
            'item_not_active' => $i % 50 === 0 ? 1 : 0,
            'loyalty_card_eligible' => $i % 4 === 0 ? 1 : 0,
        ]);

        $this->insert('pb_sku_upcs', self::UPCS, fn ($i) => [
            'item_number' => $this->item((($i - 1) % self::SKUS) + 1),
            'upc' => sprintf('%013d', 600000000000 + $i),
        ]);

        $this->insert('pb_sku_quantity_pricing', 3000, fn ($i) => [
            'item_number' => $this->item($i * 4),
            'quantity' => 2,
            'price' => sprintf('%.2f', ($i % 500) / 100 + 1.50),
        ]);

        $this->insert('pb_sku_linked_skus', 2000, fn ($i) => [
            'item_number' => $this->item($i * 5),
            'linked_item_number' => $this->item(($i % 100) + 1),
            'mandatory' => 1,
        ]);

        $this->insert('pb_sku_linkable_skus', 1000, fn ($i) => [
            'item_number' => $this->item($i * 7),
            'linkable_item_number' => $this->item(($i % 100) + 101),
        ]);
    }

    public function item(int $i): string
    {
        return sprintf('%013d', $i);
    }

    private function insert(string $table, int $count, callable $row): void
    {
        foreach (array_chunk(range(1, $count), self::BATCH) as $chunk) {
            DB::table($table)->insertOrIgnore(array_map($row, $chunk));
        }
    }
}

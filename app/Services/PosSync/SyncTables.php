<?php

namespace App\Services\PosSync;

/**
 * The eight pricebook tables exposed to POS terminals, and how they relate.
 */
final class SyncTables
{
    /** Parent entities: table => primary key. These get tombstones on delete. */
    public const ENTITIES = [
        'pb_departments' => 'department_number',
        'pb_price_groups' => 'price_group_number',
        'pb_skus' => 'item_number',
    ];

    /** Child tables: table => [parent table, foreign key column]. Sent as complete sets. */
    public const CHILDREN = [
        'pb_sku_upcs' => ['pb_skus', 'item_number'],
        'pb_sku_quantity_pricing' => ['pb_skus', 'item_number'],
        'pb_sku_linked_skus' => ['pb_skus', 'item_number'],
        'pb_sku_linkable_skus' => ['pb_skus', 'item_number'],
        'pb_price_group_quantity_pricing' => ['pb_price_groups', 'price_group_number'],
    ];

    /** Snapshot order: table => column used for chunked keyset iteration. */
    public static function all(): array
    {
        $tables = self::ENTITIES;

        foreach (array_keys(self::CHILDREN) as $child) {
            $tables[$child] = 'id';
        }

        return $tables;
    }

    /** Drop null columns; keep values exactly as the database returned them. */
    public static function row(object|array $row): array
    {
        return array_filter((array) $row, fn ($value) => $value !== null);
    }
}

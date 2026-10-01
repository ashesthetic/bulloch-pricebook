<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database triggers that stamp every write to the eight POS-synced tables.
 *
 * Triggers (rather than an Eloquent observer) are used because several existing
 * write paths bypass model events: the pricebook import (DB::table()->insert),
 * ModifierQueue / ReplaceLinkedSkus / SkuResource mass updates. Triggers see
 * all of them without modifying any existing code. TRUNCATE is the one write
 * triggers cannot see; the sync layer handles it via pb_imports (ImportGuard).
 *
 * For each write the trigger, inside the writing transaction:
 *   1. locks pb_sync_sequence (SELECT ... FOR UPDATE) and increments it,
 *   2. stamps the row's `revision` (insert/update),
 *   3. parents: writes a pb_deletions tombstone on delete,
 *      children: upserts pb_sync_child_touches for the affected parent(s).
 *
 * The sequence row lock is held until commit, so revisions become visible in
 * commit order — a reader that saw head = N never later finds a new row <= N.
 */
return new class extends Migration
{
    private const PARENTS = [
        'pb_departments' => 'department_number',
        'pb_price_groups' => 'price_group_number',
        'pb_skus' => 'item_number',
    ];

    private const CHILDREN = [
        'pb_price_group_quantity_pricing' => 'price_group_number',
        'pb_sku_upcs' => 'item_number',
        'pb_sku_quantity_pricing' => 'item_number',
        'pb_sku_linked_skus' => 'item_number',
        'pb_sku_linkable_skus' => 'item_number',
    ];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        $statements = match ($driver) {
            'mysql', 'mariadb' => $this->mysqlTriggers(),
            'sqlite' => $this->sqliteTriggers(),
            default => throw new RuntimeException("POS sync triggers are not implemented for driver [{$driver}]."),
        };

        // DDL is not transactional on MySQL: if a previous attempt failed part
        // way (e.g. missing TRIGGER privilege), clear what it left so a re-run
        // of `migrate` succeeds.
        $this->down();

        foreach ($statements as $sql) {
            DB::unprepared($sql);
        }

        // Rows written between the revision backfill and trigger creation have
        // a NULL revision. A no-op update fires the new triggers and stamps them.
        foreach (array_keys(self::PARENTS + self::CHILDREN) as $table) {
            DB::table($table)->whereNull('revision')->update(['revision' => DB::raw('revision')]);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::PARENTS + self::CHILDREN) as $table) {
            foreach (['bi', 'bu', 'ai', 'au', 'ad'] as $suffix) {
                DB::unprepared("DROP TRIGGER IF EXISTS pos_sync_{$table}_{$suffix}");
            }
        }
    }

    // ---------------------------------------------------------------------
    // MySQL / MariaDB
    // ---------------------------------------------------------------------

    private function mysqlTriggers(): array
    {
        $next = <<<'SQL'
            DECLARE r BIGINT UNSIGNED;
            SELECT revision + 1 INTO r FROM pb_sync_sequence WHERE id = 1 FOR UPDATE;
            UPDATE pb_sync_sequence SET revision = r WHERE id = 1;
        SQL;

        $sql = [];

        foreach (self::PARENTS as $table => $key) {
            $sql[] = "CREATE TRIGGER pos_sync_{$table}_bi BEFORE INSERT ON {$table} FOR EACH ROW
                BEGIN {$next} SET NEW.revision = r; END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_bu BEFORE UPDATE ON {$table} FOR EACH ROW
                BEGIN {$next} SET NEW.revision = r; END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_ad AFTER DELETE ON {$table} FOR EACH ROW
                BEGIN {$next}
                    INSERT INTO pb_deletions (entity, `key`, revision, deleted_at)
                    VALUES ('{$table}', OLD.{$key}, r, NOW());
                END";
        }

        foreach (self::CHILDREN as $table => $parent) {
            $touch = fn (string $ref) => "IF {$ref}.{$parent} IS NOT NULL THEN
                    INSERT INTO pb_sync_child_touches (child_table, parent_key, revision)
                    VALUES ('{$table}', {$ref}.{$parent}, r)
                    ON DUPLICATE KEY UPDATE revision = r;
                END IF;";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_bi BEFORE INSERT ON {$table} FOR EACH ROW
                BEGIN {$next} SET NEW.revision = r; {$touch('NEW')} END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_bu BEFORE UPDATE ON {$table} FOR EACH ROW
                BEGIN {$next} SET NEW.revision = r; {$touch('NEW')}
                    IF NOT (OLD.{$parent} <=> NEW.{$parent}) THEN {$touch('OLD')} END IF;
                END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_ad AFTER DELETE ON {$table} FOR EACH ROW
                BEGIN {$next} {$touch('OLD')} END";
        }

        return $sql;
    }

    // ---------------------------------------------------------------------
    // SQLite (test suite). SQLite cannot assign NEW.*, so AFTER triggers
    // re-update the row by rowid; the WHEN guard stops the re-update from
    // stamping itself again.
    // ---------------------------------------------------------------------

    private function sqliteTriggers(): array
    {
        $bump = 'UPDATE pb_sync_sequence SET revision = revision + 1 WHERE id = 1;';
        $current = '(SELECT revision FROM pb_sync_sequence WHERE id = 1)';

        $sql = [];

        foreach (self::PARENTS as $table => $key) {
            $sql[] = "CREATE TRIGGER pos_sync_{$table}_ai AFTER INSERT ON {$table}
                BEGIN {$bump} UPDATE {$table} SET revision = {$current} WHERE rowid = NEW.rowid; END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_au AFTER UPDATE ON {$table}
                WHEN NEW.revision IS OLD.revision
                BEGIN {$bump} UPDATE {$table} SET revision = {$current} WHERE rowid = NEW.rowid; END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_ad AFTER DELETE ON {$table}
                BEGIN {$bump}
                    INSERT INTO pb_deletions (entity, key, revision, deleted_at)
                    VALUES ('{$table}', OLD.{$key}, {$current}, datetime('now'));
                END";
        }

        foreach (self::CHILDREN as $table => $parent) {
            $touch = fn (string $ref, string $extra = '') => "INSERT INTO pb_sync_child_touches (child_table, parent_key, revision)
                    SELECT '{$table}', {$ref}.{$parent}, {$current}
                    WHERE {$ref}.{$parent} IS NOT NULL {$extra}
                    ON CONFLICT (child_table, parent_key) DO UPDATE SET revision = excluded.revision;";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_ai AFTER INSERT ON {$table}
                BEGIN {$bump} UPDATE {$table} SET revision = {$current} WHERE rowid = NEW.rowid; {$touch('NEW')} END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_au AFTER UPDATE ON {$table}
                WHEN NEW.revision IS OLD.revision
                BEGIN {$bump} UPDATE {$table} SET revision = {$current} WHERE rowid = NEW.rowid;
                    {$touch('NEW')}
                    {$touch('OLD', "AND OLD.{$parent} IS NOT NEW.{$parent}")}
                END";

            $sql[] = "CREATE TRIGGER pos_sync_{$table}_ad AFTER DELETE ON {$table}
                BEGIN {$bump} {$touch('OLD')} END";
        }

        return $sql;
    }
};

<?php

namespace App\Services\PosSync;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Builds one page of the POS change feed.
 *
 * A run starts with since=N and no cursor. The first page pins to_revision to
 * the current committed revision. Every later page of the run carries that
 * to_revision in its cursor and serves only rows with revision in
 * (since, to_revision]. A row written mid-run gets a revision above
 * to_revision and is left for the next run.
 *
 * Within a run the stages are served in a fixed order: departments, price
 * groups, skus, deletions, then the five child-set stages. Each stage is
 * keyset-paginated.
 */
class ChangeFeed
{
    public const CURSOR_VERSION = 1;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /** @return list<array{type: string, table?: string}> */
    public static function stages(): array
    {
        $stages = [];

        foreach (array_keys(SyncTables::ENTITIES) as $table) {
            $stages[] = ['type' => 'entity', 'table' => $table];
        }

        $stages[] = ['type' => 'deletions'];

        foreach (array_keys(SyncTables::CHILDREN) as $table) {
            $stages[] = ['type' => 'child', 'table' => $table];
        }

        return $stages;
    }

    /**
     * Encode the JSON body. The checksum is sha256 over the exact bytes of the
     * payload serialized without the checksum; the body is those bytes with
     * `,"checksum":"<hex>"` spliced in before the closing brace. A client can
     * verify by cutting the body at the last `,"checksum":"`, appending `}`
     * and hashing.
     */
    public static function encode(array $payload): array
    {
        $json = json_encode($payload, self::JSON_FLAGS);
        $checksum = hash('sha256', $json);

        return [substr($json, 0, -1).',"checksum":"'.$checksum.'"}', $checksum];
    }

    /**
     * @param  array{since: int, to: int, stage: int, after_rev: ?int, after_key: ?string}  $position
     */
    public function page(array $position, int $limit, int $terminalId): array
    {
        $since = $position['since'];
        $to = $position['to'];
        $stages = self::stages();

        $entities = array_fill_keys(array_keys(SyncTables::ENTITIES), []);
        $childSets = array_fill_keys(array_keys(SyncTables::CHILDREN), []);
        $deletions = [];

        $remaining = $limit;
        $stage = $position['stage'];
        $afterRev = $position['after_rev'];
        $afterKey = $position['after_key'];
        $next = null;

        while ($stage < count($stages) && $remaining > 0) {
            $def = $stages[$stage];

            [$items, $last, $more] = match ($def['type']) {
                'entity' => $this->entityStage($def['table'], $since, $to, $afterRev, $afterKey, $remaining),
                'deletions' => $this->deletionStage($since, $to, $afterRev, $afterKey, $remaining),
                'child' => $this->childStage($def['table'], $since, $to, $afterKey, $remaining),
            };

            match ($def['type']) {
                'entity' => array_push($entities[$def['table']], ...$items),
                'deletions' => array_push($deletions, ...$items),
                'child' => $childSets[$def['table']] += $items,
            };

            $remaining -= $last['consumed'];

            if ($more) {
                $next = ['stage' => $stage, 'after_rev' => $last['rev'], 'after_key' => $last['key']];
                break;
            }

            $stage++;
            $afterRev = null;
            $afterKey = null;
        }

        if ($next === null && $stage < count($stages)) {
            // Page filled exactly at a stage boundary; resume at the next stage.
            $next = ['stage' => $stage, 'after_rev' => null, 'after_key' => null];
        }

        return [
            'from_revision' => $since,
            'to_revision' => $to,
            'complete' => $next === null,
            'next_cursor' => $next === null ? null : $this->encodeCursor($terminalId, $since, $to, $next),
            'entities' => $entities,
            'child_sets' => array_map(fn (array $sets) => (object) $sets, $childSets),
            'deletions' => $deletions,
        ];
    }

    public function encodeCursor(int $terminalId, int $since, int $to, array $next): string
    {
        $payload = json_encode([
            'v' => self::CURSOR_VERSION,
            't' => $terminalId,
            's' => $since,
            'r' => $to,
            'g' => $next['stage'],
            'ar' => $next['after_rev'],
            'ak' => $next['after_key'],
            'i' => now()->getTimestamp(),
        ]);

        return rtrim(strtr(Crypt::encryptString($payload), '+/', '-_'), '=');
    }

    /**
     * @return array{since: int, to: int, stage: int, after_rev: ?int, after_key: ?string}|null
     */
    public function decodeCursor(string $cursor, int $terminalId): ?array
    {
        try {
            $data = json_decode(Crypt::decryptString(strtr($cursor, '-_', '+/')), true);
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($data)
            || ($data['v'] ?? null) !== self::CURSOR_VERSION
            || ($data['t'] ?? null) !== $terminalId
            || ! is_int($data['i'] ?? null)
            || $data['i'] < now()->getTimestamp() - (int) config('pos-sync.cursor_ttl', 3600)
            || ! is_int($data['g'] ?? null)
            || $data['g'] < 0 || $data['g'] >= count(self::stages())) {
            return null;
        }

        return [
            'since' => (int) $data['s'],
            'to' => (int) $data['r'],
            'stage' => $data['g'],
            'after_rev' => $data['ar'] === null ? null : (int) $data['ar'],
            'after_key' => $data['ak'] === null ? null : (string) $data['ak'],
        ];
    }

    // ------------------------------------------------------------------

    private function entityStage(string $table, int $since, int $to, ?int $afterRev, ?string $afterKey, int $limit): array
    {
        $key = SyncTables::ENTITIES[$table];

        $rows = $this->keyset(DB::table($table), 'revision', $key, $since, $to, $afterRev, $afterKey)
            ->limit($limit + 1)
            ->get();

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();

        return [
            $rows->map(fn ($row) => SyncTables::row($row))->all(),
            ['consumed' => $rows->count(), 'rev' => $last?->revision, 'key' => $last === null ? null : (string) $last->{$key}],
            $more,
        ];
    }

    private function deletionStage(int $since, int $to, ?int $afterRev, ?string $afterKey, int $limit): array
    {
        $query = $this->keyset(DB::table('pb_deletions'), 'revision', 'id', $since, $to, $afterRev, $afterKey)
            ->select(['id', 'entity', 'key', 'revision']);

        // Skip a tombstone when the key has since been re-created (revision <= to).
        // Otherwise a client applying pages in order would delete the live row.
        $query->where(function (Builder $q) use ($to) {
            foreach (SyncTables::ENTITIES as $table => $pk) {
                $q->orWhere(fn (Builder $q) => $q->where('entity', $table)
                    ->whereNotExists(fn (Builder $s) => $s->from($table)
                        ->whereColumn("{$table}.{$pk}", 'pb_deletions.key')
                        ->where("{$table}.revision", '<=', $to)));
            }
        });

        $rows = $query->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();

        return [
            $rows->map(fn ($r) => ['entity' => $r->entity, 'key' => $r->key, 'revision' => $r->revision])->all(),
            ['consumed' => $rows->count(), 'rev' => $last?->revision, 'key' => $last === null ? null : (string) $last->id],
            $more,
        ];
    }

    private function childStage(string $child, int $since, int $to, ?string $afterKey, int $limit): array
    {
        [$parentTable, $fk] = SyncTables::CHILDREN[$child];
        $parentPk = SyncTables::ENTITIES[$parentTable];

        // A touch's revision is the latest change to that parent's child set. If
        // it is within (since, to], the set has not changed since to_revision,
        // so the complete current set equals the set as of to_revision.
        $touches = DB::table('pb_sync_child_touches')
            ->where('child_table', $child)
            ->where('revision', '>', $since)
            ->where('revision', '<=', $to)
            ->when($afterKey !== null, fn ($q) => $q->where('parent_key', '>', $afterKey))
            ->orderBy('parent_key')
            ->limit($limit + 1)
            ->pluck('parent_key');

        $more = $touches->count() > $limit;
        $parents = $touches->take($limit)->map(fn ($k) => (string) $k)->values();

        if ($parents->isEmpty()) {
            return [[], ['consumed' => 0, 'rev' => null, 'key' => null], false];
        }

        // Child sets of deleted parents are dropped by the client with the tombstone.
        $live = DB::table($parentTable)->whereIn($parentPk, $parents->all())->pluck($parentPk)
            ->map(fn ($k) => (string) $k)->flip();

        $rows = DB::table($child)
            ->whereIn($fk, $live->keys()->all())
            ->orderBy($fk)
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($row) => (string) $row->{$fk});

        $sets = [];
        foreach ($parents as $parent) {
            if ($live->has($parent)) {
                // An empty list is meaningful: every child row was removed.
                $sets[$parent] = ($rows->get($parent) ?? collect())->map(fn ($row) => SyncTables::row($row))->values()->all();
            }
        }

        return [$sets, ['consumed' => $parents->count(), 'rev' => null, 'key' => $parents->last()], $more];
    }

    /** revision in (since, to], strictly after (afterRev, afterKey), ordered by (revision, key). */
    private function keyset(Builder $query, string $revCol, string $keyCol, int $since, int $to, ?int $afterRev, ?string $afterKey): Builder
    {
        return $query
            ->where($revCol, '>', $since)
            ->where($revCol, '<=', $to)
            ->when($afterRev !== null, fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where($revCol, '>', $afterRev)
                ->orWhere(fn (Builder $q) => $q->where($revCol, $afterRev)->where($keyCol, '>', $afterKey))))
            ->orderBy($revCol)
            ->orderBy($keyCol);
    }
}

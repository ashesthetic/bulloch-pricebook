<?php

namespace App\Services\PosSync;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Generates and locates gzipped NDJSON snapshots of the eight synced tables.
 *
 * File layout (one JSON document per line):
 *   {"type":"meta","revision":R,"generated_at":"...","tables":[...]}
 *   {"table":"pb_skus","row":{...}}            (null columns omitted)
 *   ...
 *   {"type":"end","revision":R,"counts":{"pb_skus":N,...}}
 *
 * The trailing "end" line lets a client detect a truncated download.
 * manifest.json beside the files names the latest snapshot and its sha256.
 */
class SnapshotStore
{
    private const CHUNK = 1000;

    public function directory(): string
    {
        return rtrim(config('pos-sync.snapshot_path'), '/');
    }

    public function path(string $file): string
    {
        return $this->directory().'/'.basename($file);
    }

    public function manifest(): ?array
    {
        $file = $this->directory().'/manifest.json';

        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) && isset($data['revision'], $data['file'], $data['sha256']) ? $data : null;
    }

    /**
     * Write a snapshot file at a single consistent revision (not yet served;
     * see publish()).
     *
     * @return array{revision: int, file: string, sha256: string, size: int, generated_at: string, counts: array<string, int>}
     */
    public function generate(): array
    {
        $dir = $this->directory();

        if (! is_dir($dir) && ! mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException("Cannot create snapshot directory {$dir}");
        }

        $tmp = $dir.'/.snapshot-'.bin2hex(random_bytes(6)).'.tmp';
        $gz = gzopen($tmp, 'wb6');

        if ($gz === false) {
            throw new RuntimeException("Cannot open {$tmp} for writing");
        }

        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        $generatedAt = now()->toIso8601String();
        $counts = [];

        try {
            // All reads happen inside one consistent-read transaction, so the
            // revision and every row come from the same point in time.
            $this->beginConsistentSnapshot();

            try {
                $revision = (int) DB::table('pb_sync_sequence')->where('id', 1)->value('revision');

                gzwrite($gz, json_encode([
                    'type' => 'meta',
                    'revision' => $revision,
                    'generated_at' => $generatedAt,
                    'tables' => array_keys(SyncTables::all()),
                ], $flags)."\n");

                foreach (SyncTables::all() as $table => $key) {
                    $counts[$table] = 0;

                    foreach (DB::table($table)->lazyById(self::CHUNK, $key) as $row) {
                        gzwrite($gz, json_encode(['table' => $table, 'row' => SyncTables::row($row)], $flags)."\n");
                        $counts[$table]++;
                    }
                }
            } finally {
                $this->endConsistentSnapshot();
            }

            gzwrite($gz, json_encode(['type' => 'end', 'revision' => $revision, 'counts' => $counts], $flags)."\n");
        } catch (\Throwable $e) {
            gzclose($gz);
            @unlink($tmp);

            throw $e;
        }

        gzclose($gz);

        $file = "snapshot-{$revision}.ndjson.gz";
        $final = $dir.'/'.$file;
        rename($tmp, $final);

        return [
            'revision' => $revision,
            'file' => $file,
            'sha256' => hash_file('sha256', $final),
            'size' => filesize($final),
            'generated_at' => $generatedAt,
            'counts' => $counts,
        ];
    }

    /** Make a generated snapshot the one served to terminals, then prune old files. */
    public function publish(array $manifest): void
    {
        $dir = $this->directory();
        $file = $manifest['file'];

        $manifestTmp = $dir.'/.manifest.json.tmp';
        file_put_contents($manifestTmp, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        rename($manifestTmp, $dir.'/manifest.json');

        $this->prune($file);
    }

    public function discard(array $manifest): void
    {
        $current = $this->manifest();

        if ($current === null || $current['file'] !== $manifest['file']) {
            @unlink($this->path($manifest['file']));
        }
    }

    private bool $rawTransaction = false;

    private function beginConsistentSnapshot(): void
    {
        // Normal path (scheduler): a fresh InnoDB consistent-read snapshot.
        // Inside an already-open transaction (tests) fall back to a savepoint,
        // which reads from the enclosing transaction's snapshot.
        $this->rawTransaction = DB::transactionLevel() === 0
            && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        if ($this->rawTransaction) {
            DB::unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            DB::unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        } else {
            DB::beginTransaction();
        }
    }

    private function endConsistentSnapshot(): void
    {
        // Read-only work: commit and rollback are equivalent; commit releases
        // metadata locks so a waiting import TRUNCATE can proceed.
        $this->rawTransaction ? DB::unprepared('COMMIT') : DB::commit();
    }

    /** Keep the newest N snapshot files (always including $current). */
    private function prune(string $current): void
    {
        $files = glob($this->directory().'/snapshot-*.ndjson.gz') ?: [];

        usort($files, fn ($a, $b) => $this->revisionOf($b) <=> $this->revisionOf($a));

        $keep = max(1, (int) config('pos-sync.snapshot_keep', 2));

        foreach (array_slice($files, $keep) as $old) {
            if (basename($old) !== $current) {
                @unlink($old);
            }
        }
    }

    private function revisionOf(string $file): int
    {
        return preg_match('/snapshot-(\d+)\.ndjson\.gz$/', $file, $m) ? (int) $m[1] : 0;
    }
}

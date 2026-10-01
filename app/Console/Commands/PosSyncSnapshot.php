<?php

namespace App\Console\Commands;

use App\Services\PosSync\ImportGuard;
use App\Services\PosSync\SnapshotStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PosSyncSnapshot extends Command
{
    protected $signature = 'pos-sync:snapshot {--force : Generate even if the revision is unchanged}';

    protected $description = 'Generate the gzipped NDJSON pricebook snapshot served to POS terminals';

    public function handle(ImportGuard $guard, SnapshotStore $store): int
    {
        $state = $guard->state();

        if (! $state->available) {
            $this->warn("Skipped: pricebook unavailable ({$state->unavailableReason}).");

            return self::SUCCESS;
        }

        $current = $store->manifest();

        if (! $this->option('force') && $current !== null
            && $current['revision'] === $state->revision
            && is_file($store->path($current['file']))) {
            $this->info("Snapshot already current at revision {$state->revision}.");

            return self::SUCCESS;
        }

        $importBefore = DB::table('pb_imports')->max('id');
        $started = microtime(true);

        $manifest = $store->generate();

        // An import that started while we were reading could have truncated
        // tables under us. Discard the file; the previous snapshot stays live.
        if (DB::table('pb_imports')->max('id') !== $importBefore || ! $guard->state()->available) {
            $store->discard($manifest);
            $this->error('An import started during snapshot generation; snapshot discarded.');

            return self::FAILURE;
        }

        $store->publish($manifest);

        $this->info(sprintf(
            'Snapshot %s at revision %d (%s rows, %.1f KB, %.2fs).',
            $manifest['file'],
            $manifest['revision'],
            number_format(array_sum($manifest['counts'])),
            $manifest['size'] / 1024,
            microtime(true) - $started,
        ));

        return self::SUCCESS;
    }
}

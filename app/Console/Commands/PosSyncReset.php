<?php

namespace App\Console\Commands;

use App\Services\PosSync\ImportGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PosSyncReset extends Command
{
    protected $signature = 'pos-sync:reset {--force : Skip the confirmation prompt}';

    protected $description = 'Force every POS terminal to re-download a full snapshot (e.g. after restoring a database backup or clearing a stuck/failed import)';

    public function handle(ImportGuard $guard): int
    {
        if (DB::table('pb_imports')->where('status', 'running')->exists()) {
            $this->warn('A pricebook import is marked as running. Resetting acknowledges it as finished.');
        }

        if (! $this->option('force') && ! $this->confirm('All terminals will re-download the full pricebook. Continue?')) {
            return self::SUCCESS;
        }

        $state = $guard->reset();

        $this->info("Reset at revision {$state->revision}. Run `php artisan pos-sync:snapshot` now so terminals can recover.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\PosTerminal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class StockSyncAllow extends Command
{
    protected $signature = 'stock:sync-allow
        {code? : The terminal code the dashboard uses; leave out to list them}
        {--revoke : Take the access away}';

    protected $description = 'Let the dashboard’s terminal use stock sync (registers don’t need it)';

    public function handle(): int
    {
        $code = $this->argument('code');

        if ($code === null) {
            $allowed = DB::table('stock_sync_clients')->pluck('pos_terminal_id')->all();
            $this->table(['Code', 'Name', 'Active', 'Stock sync'], PosTerminal::query()->orderBy('terminal_code')->get()
                ->map(fn (PosTerminal $t) => [$t->terminal_code, $t->name, $t->active ? 'yes' : 'no', in_array($t->id, $allowed, true) ? 'allowed' : 'no']));

            return self::SUCCESS;
        }

        $terminal = PosTerminal::query()->where('terminal_code', $code)->first();

        if ($terminal === null) {
            $this->error("There is no terminal {$code}. Run stock:sync-allow without a code to list them.");

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            DB::table('stock_sync_clients')->where('pos_terminal_id', $terminal->id)->delete();
            $this->info("{$terminal->terminal_code} can no longer use stock sync.");

            return self::SUCCESS;
        }

        DB::table('stock_sync_clients')->insertOrIgnore(['pos_terminal_id' => $terminal->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->info("{$terminal->terminal_code} ({$terminal->name}) can use stock sync.");

        return self::SUCCESS;
    }
}

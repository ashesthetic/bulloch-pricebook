<?php

namespace App\Console\Commands;

use App\Models\PosTerminal;
use Illuminate\Console\Command;

class PosTerminalRevoke extends Command
{
    protected $signature = 'pos:terminal-revoke {code : Terminal code}';

    protected $description = 'Deactivate a POS terminal and destroy its token';

    public function handle(): int
    {
        $terminal = PosTerminal::where('terminal_code', $this->argument('code'))->first();

        if ($terminal === null) {
            $this->error('Terminal not found.');

            return self::FAILURE;
        }

        $terminal->forceFill(['active' => false, 'token_hash' => null])->save();

        $this->info("Terminal {$terminal->terminal_code} revoked. Issue a new token with pos:terminal-issue {$terminal->terminal_code} --rotate.");

        return self::SUCCESS;
    }
}

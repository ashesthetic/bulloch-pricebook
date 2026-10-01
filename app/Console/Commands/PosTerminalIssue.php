<?php

namespace App\Console\Commands;

use App\Models\PosTerminal;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class PosTerminalIssue extends Command
{
    protected $signature = 'pos:terminal-issue
        {code : Unique terminal code, e.g. REG01}
        {name? : Human-readable name (required for a new terminal)}
        {--rotate : Replace the token of an existing terminal}';

    protected $description = 'Create a POS terminal (or rotate its token) and print the bearer token once';

    public function handle(): int
    {
        $code = (string) $this->argument('code');
        $terminal = PosTerminal::where('terminal_code', $code)->first();

        if ($terminal !== null && ! $this->option('rotate')) {
            $this->error("Terminal {$code} already exists. Use --rotate to replace its token.");

            return self::FAILURE;
        }

        if ($terminal === null && blank($this->argument('name'))) {
            $this->error('A name is required when creating a new terminal.');

            return self::FAILURE;
        }

        $token = Str::random(64);

        $terminal ??= new PosTerminal(['terminal_code' => $code]);
        $terminal->name = $this->argument('name') ?: $terminal->name;
        $terminal->token_hash = PosTerminal::hashToken($token);
        $terminal->active = true;
        $terminal->save();

        // Printed to the operator's console only. Never logged or stored.
        $this->info("Terminal {$terminal->terminal_code} ({$terminal->name}) is active.");
        $this->line('Bearer token (shown once, store it on the terminal now):');
        $this->line($token);

        return self::SUCCESS;
    }
}

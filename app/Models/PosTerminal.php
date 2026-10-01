<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosTerminal extends Model
{
    protected $table = 'pos_terminals';

    protected $fillable = [
        'name',
        'terminal_code',
        'token_hash',
        'last_seen_at',
        'last_revision_synced',
        'active',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'active' => 'boolean',
        'last_seen_at' => 'datetime',
        'last_revision_synced' => 'integer',
    ];

    public static function hashToken(string $token): string
    {
        // Tokens are 64 random characters, so a fast hash is appropriate and
        // allows an indexed lookup (same approach as Laravel Sanctum).
        return hash('sha256', $token);
    }
}

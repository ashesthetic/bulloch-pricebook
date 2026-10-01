<?php

return [

    // Page size for GET /api/pos/sync/changes.
    'default_limit' => 500,
    'max_limit' => 1000,

    // Opaque pagination cursors expire after this many seconds.
    'cursor_ttl' => 3600,

    // Per-terminal request limits.
    'rate_limit_per_minute' => (int) env('POS_SYNC_RATE_LIMIT', 120),
    'snapshot_rate_limit_per_hour' => (int) env('POS_SYNC_SNAPSHOT_RATE_LIMIT', 10),

    // last_seen_at is written at most once per this many seconds per terminal.
    'last_seen_throttle' => 60,

    // Directory holding pre-generated snapshots and manifest.json.
    'snapshot_path' => env('POS_SYNC_SNAPSHOT_PATH', storage_path('app/pos-sync')),

    // Number of snapshot files to keep.
    'snapshot_keep' => 2,

    // Seconds a terminal is told to wait when the pricebook is unavailable.
    'retry_after' => 60,

];

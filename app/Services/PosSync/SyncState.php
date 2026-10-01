<?php

namespace App\Services\PosSync;

final class SyncState
{
    public function __construct(
        public readonly int $revision,
        public readonly int $resetRevision,
        public readonly bool $available,
        public readonly ?string $unavailableReason = null,
    ) {}
}

<?php

namespace App\Services\PosSync;

use Illuminate\Support\Facades\DB;

/**
 * Protects terminals from the pricebook import, which TRUNCATEs every synced
 * table (invisible to the revision triggers) and then reloads it.
 *
 * Only imports newer than pb_sync_sequence.last_import_id are considered:
 *  - running, or failed (tables may be empty/partial)  => sync unavailable (503)
 *  - completed                                         => acknowledged: reset_revision
 *    is set to the current revision, so terminals behind it must re-snapshot
 *    (that is how rows removed by the import reach them).
 */
class ImportGuard
{
    /** Current sync state in a single query, acknowledging a finished import if needed. */
    public function state(): SyncState
    {
        $row = $this->read();

        if ($row === null) {
            return new SyncState(0, 0, false, 'sync_not_initialised');
        }

        $pending = $row->latest_import_id !== null
            && ($row->last_import_id === null || (int) $row->latest_import_id > (int) $row->last_import_id);

        if ($pending) {
            if ($row->latest_import_status !== 'completed') {
                return new SyncState((int) $row->revision, (int) $row->reset_revision, false, 'pricebook_import_'.$row->latest_import_status);
            }

            $row = $this->acknowledgeImport((int) $row->latest_import_id);
        }

        return new SyncState((int) $row->revision, (int) $row->reset_revision, true);
    }

    /**
     * Force every terminal to re-snapshot and mark all existing imports as
     * acknowledged. Used by `pos-sync:reset` (e.g. after restoring a backup).
     *
     * The sequence also jumps to the time-based floor (see the
     * create_pb_sync_sequence migration): after a restore the counter is
     * behind what terminals hold, and without the jump new revisions would
     * reuse numbers terminals have already synced.
     */
    public function reset(): SyncState
    {
        DB::transaction(function () {
            $sequence = DB::table('pb_sync_sequence')->where('id', 1)->lockForUpdate()->first();
            $revision = max((int) $sequence->revision, time() * 1_000_000);

            DB::table('pb_sync_sequence')->where('id', 1)->update([
                'revision' => $revision,
                'reset_revision' => $revision,
                'last_import_id' => DB::table('pb_imports')->max('id'),
            ]);
        });

        return $this->state();
    }

    private function read(): ?object
    {
        $latest = DB::table('pb_imports')->orderByDesc('id')->limit(1);

        return DB::table('pb_sync_sequence')
            ->where('id', 1)
            ->select(['revision', 'reset_revision', 'last_import_id'])
            ->selectSub((clone $latest)->select('id'), 'latest_import_id')
            ->selectSub((clone $latest)->select('status'), 'latest_import_status')
            ->first();
    }

    private function acknowledgeImport(int $importId): object
    {
        DB::transaction(function () use ($importId) {
            $sequence = DB::table('pb_sync_sequence')->where('id', 1)->lockForUpdate()->first();

            if ($sequence->last_import_id === null || (int) $sequence->last_import_id < $importId) {
                DB::table('pb_sync_sequence')->where('id', 1)->update([
                    'reset_revision' => $sequence->revision,
                    'last_import_id' => $importId,
                ]);
            }
        });

        return $this->read();
    }
}

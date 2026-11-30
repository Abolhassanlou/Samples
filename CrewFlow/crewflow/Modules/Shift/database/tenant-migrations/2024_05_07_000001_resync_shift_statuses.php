<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Shift status now has a separate "awaiting_confirmation" state (someone is
 * assigned but nobody has confirmed) and goes back to "open" when every
 * assignment has been removed. Re-derives it once for existing rows that were
 * left on a stale "partially_filled".
 */
return new class extends Migration
{
    public function up(): void
    {
        $active = fn (string $status) => DB::table('assignments')
            ->whereColumn('assignments.shift_id', 'shifts.id')
            ->where('assignments.status', $status);

        // Nobody confirmed, someone pending → awaiting confirmation.
        DB::table('shifts')
            ->where('status', 'partially_filled')
            ->whereNotExists($active('confirmed'))
            ->whereExists($active('pending_worker_confirmation'))
            ->update(['status' => 'awaiting_confirmation']);

        // Nobody active at all → open.
        DB::table('shifts')
            ->whereIn('status', ['partially_filled', 'filled'])
            ->whereNotExists($active('confirmed'))
            ->whereNotExists($active('pending_worker_confirmation'))
            ->update(['status' => 'open']);
    }

    public function down(): void
    {
        // Statuses are derived; nothing to restore.
    }
};

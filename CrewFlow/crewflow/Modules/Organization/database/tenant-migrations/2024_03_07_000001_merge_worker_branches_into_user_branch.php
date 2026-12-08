<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One place for "which branches belong to this person": user_branch. For a dispatcher it limits what they
        // see; for a worker it adds branches to the home branch. What was saved in worker_branches moves over.
        if (! Schema::hasTable('worker_branches')) {
            return;
        }

        foreach (DB::table('worker_branches')->get() as $row) {
            DB::table('user_branch')->insertOrIgnore([
                'user_id' => $row->user_id,
                'branch_id' => $row->branch_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::drop('worker_branches');
    }

    public function down(): void
    {
        // Nothing to restore: the rows stay in user_branch.
    }
};

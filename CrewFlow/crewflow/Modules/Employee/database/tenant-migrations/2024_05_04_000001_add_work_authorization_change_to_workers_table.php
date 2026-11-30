<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers WHY a worker's work authorization went back to "pending": the
 * worker changed their own type or expiry date, which withdraws an admin's
 * earlier confirmation (WorkerController::update). Without it the admin
 * only sees "pending" — the same thing a brand-new worker shows — and
 * can't tell a changed document from one never reviewed, or what it said
 * before. Shape: { at: ISO-8601 time, previous: { status, type,
 * expiry_date } } — `previous` is what the admin last confirmed.
 *
 * NULL means nothing is awaiting review because of a change. It is set
 * only by a worker's own edit and cleared only when an admin changes the
 * status (a decision was made); the workers API never accepts it from a
 * client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->json('work_authorization_change')->nullable()->after('work_authorization_expiry_date');
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn('work_authorization_change');
        });
    }
};

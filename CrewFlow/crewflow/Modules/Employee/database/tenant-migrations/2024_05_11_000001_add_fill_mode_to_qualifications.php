<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qualifications', function (Blueprint $table) {
            // Who records it: the company grants it (default — how every
            // qualification worked until now) or the worker declares it
            // themselves from their own profile ("Driving licence — yes, valid
            // until …").
            $table->string('filled_by')->default('company')->after('requires_expiry'); // company | worker
            // For a company-granted one: may the worker see they hold it? false =
            // internal only, never shown to them (nor named in a shift's
            // requirements they can see).
            $table->boolean('visible_to_worker')->default(true)->after('filled_by');
            // For a worker-declared one: does the claim count for shifts and
            // Find workers straight away, or only once an admin verifies it?
            $table->boolean('requires_verification')->default(true)->after('visible_to_worker');
        });

        Schema::table('worker_qualifications', function (Blueprint $table) {
            // false = a worker's claim still waiting for an admin; it doesn't
            // count for shifts until verified. Every existing row is verified.
            $table->boolean('is_verified')->default(true)->after('note');
            $table->foreignId('verified_by')->nullable()->after('is_verified')->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable()->after('verified_by');
        });
    }

    public function down(): void
    {
        Schema::table('worker_qualifications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['is_verified', 'verified_at']);
        });

        Schema::table('qualifications', function (Blueprint $table) {
            $table->dropColumn(['filled_by', 'visible_to_worker', 'requires_verification']);
        });
    }
};

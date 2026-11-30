<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_field_definitions', function (Blueprint $table) {
            // false = internal: only the company sees the question and fills in
            // the answer (on the worker's profile in the admin panel). The
            // worker is never sent the question or their answer.
            $table->boolean('visible_to_worker')->default(true)->after('has_expiry');
        });
    }

    public function down(): void
    {
        Schema::table('custom_field_definitions', function (Blueprint $table) {
            $table->dropColumn('visible_to_worker');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The part of base_amount that is a fixed cost (set by hand in Accounting). NULL = not set: then the whole
        // amount of a "fixed" shift is the fixed cost, and the amount of an hourly shift is the hourly cost.
        Schema::table('work_logs', function (Blueprint $table) {
            $table->decimal('fixed_part', 10, 2)->nullable()->after('base_amount');
        });
    }

    public function down(): void
    {
        Schema::table('work_logs', function (Blueprint $table) {
            $table->dropColumn('fixed_part');
        });
    }
};

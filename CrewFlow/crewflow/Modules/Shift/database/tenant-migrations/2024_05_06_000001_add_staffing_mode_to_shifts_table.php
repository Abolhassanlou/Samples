<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            // open (default): workers browse the shift and apply, a dispatcher
            // picks from the applicants — exactly how every shift worked before.
            // assign: the dispatcher chooses the people (the admin's "Find
            // workers" list) and each one confirms. Workers never see it in the
            // browsable list and can't apply; it only appears for someone once
            // they've been assigned to it.
            $table->string('staffing_mode')->default('open')->after('qualification_policy');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('staffing_mode');
        });
    }
};

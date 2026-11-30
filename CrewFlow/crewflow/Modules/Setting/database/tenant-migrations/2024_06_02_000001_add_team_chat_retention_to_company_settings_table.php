<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_settings', function (Blueprint $table) {
            // How long an Event team's chat is kept once the event is over.
            // null = keep forever, 0 = delete when the event ends, N = N days after.
            $table->unsignedSmallInteger('team_chat_retention_days')->nullable()->after('gps_checkin_required');
        });
    }

    public function down(): void
    {
        Schema::table('company_settings', function (Blueprint $table) {
            $table->dropColumn('team_chat_retention_days');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            // The group chat of one Event team (a car, a crew …). Needs Shift's
            // `event_teams` table, which Shift's own (earlier) migration creates.
            $table->foreignId('event_team_id')->nullable()->after('event_id')->constrained('event_teams')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('event_team_id');
        });
    }
};

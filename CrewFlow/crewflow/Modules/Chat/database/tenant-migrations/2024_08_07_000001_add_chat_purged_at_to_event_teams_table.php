<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_teams', function (Blueprint $table) {
            // Set when the team's chat was deleted by the retention setting, so
            // adding someone to the team later does not open a new chat.
            $table->timestamp('chat_purged_at')->nullable()->after('chat_conversation_id');
        });
    }

    public function down(): void
    {
        Schema::table('event_teams', function (Blueprint $table) {
            $table->dropColumn('chat_purged_at');
        });
    }
};

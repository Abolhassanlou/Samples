<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_settings', function (Blueprint $table) {
            // Which kinds of place the company's events can have: on_site (the worker goes there
            // by themselves), meeting_point (everybody meets first, then goes together) and online
            // (a link). null = all three.
            $table->json('event_location_types')->nullable()->after('team_chat_retention_days');
            // Whether an event needs an address (an online event never does).
            $table->boolean('event_requires_address')->default(true)->after('event_location_types');
        });
    }

    public function down(): void
    {
        Schema::table('company_settings', function (Blueprint $table) {
            $table->dropColumn(['event_location_types', 'event_requires_address']);
        });
    }
};

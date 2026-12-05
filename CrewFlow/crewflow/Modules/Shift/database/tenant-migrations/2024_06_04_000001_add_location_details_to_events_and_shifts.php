<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the admin fills in once per event ...
        Schema::table('events', function (Blueprint $table) {
            // on_site | meeting_point | online
            $table->string('location_type')->default('on_site')->after('description');
            $table->string('meeting_address')->nullable()->after('location_lng');
            // The meeting time is either "N minutes before the start" or an exact time of day.
            $table->unsignedSmallInteger('meeting_minutes_before')->nullable()->after('meeting_address');
            $table->string('meeting_time', 5)->nullable()->after('meeting_minutes_before'); // 'HH:MM'
            $table->string('online_link', 500)->nullable()->after('meeting_time');
            $table->text('online_instructions')->nullable()->after('online_link');
        });

        // ... and what every day (shift) of it carries, worked out for that day.
        Schema::table('shifts', function (Blueprint $table) {
            $table->string('meeting_address')->nullable()->after('location_lng');
            $table->dateTime('meeting_at')->nullable()->after('meeting_address');
            $table->string('online_link', 500)->nullable()->after('meeting_at');
            $table->text('online_instructions')->nullable()->after('online_link');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn(['meeting_address', 'meeting_at', 'online_link', 'online_instructions']);
        });

        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['location_type', 'meeting_address', 'meeting_minutes_before', 'meeting_time', 'online_link', 'online_instructions']);
        });
    }
};

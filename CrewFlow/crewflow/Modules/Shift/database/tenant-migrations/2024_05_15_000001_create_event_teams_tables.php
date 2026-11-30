<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A Team is a small group of an Event's assigned workers for ONE day
        // (a car, a table, an entrance crew …). Members are workers; the
        // day's active assignments decide who may be in a team.
        Schema::create('event_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('name');
            $table->unsignedSmallInteger('capacity')->nullable(); // e.g. seats in the car
            $table->foreignId('leader_id')->nullable()->constrained('users')->nullOnDelete(); // lead / driver
            $table->text('note')->nullable(); // meeting point, time …
            $table->unsignedSmallInteger('position')->default(0);
            // Set by the Chat module when it opens the team's group chat; a plain
            // number (no foreign key) so Shift stays independent of Chat.
            $table->unsignedBigInteger('chat_conversation_id')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'date']);
        });

        Schema::create('event_team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_team_id')->constrained('event_teams')->cascadeOnDelete();
            $table->foreignId('worker_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['event_team_id', 'worker_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_team_members');
        Schema::dropIfExists('event_teams');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per reminder actually sent, so the every-few-minutes
        // scheduler never emails the same worker the same reminder twice.
        // Cleared for a shift whenever its time changes, so the reminders
        // fire again for the new time.
        Schema::create('shift_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // day | hour
            $table->dateTime('sent_at');

            $table->unique(['assignment_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_reminders');
    }
};

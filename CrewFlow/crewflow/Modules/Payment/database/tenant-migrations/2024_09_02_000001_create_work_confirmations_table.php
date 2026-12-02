<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->unique()->constrained('assignments')->cascadeOnDelete();
            $table->foreignId('worker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();

            // What counts: the hours the worker handed in, until the company corrects them on approval.
            $table->dateTime('started_at');
            $table->dateTime('ended_at');
            $table->unsignedSmallInteger('break_minutes')->default(0);

            // What the worker originally handed in (kept when the company corrects the hours).
            $table->dateTime('submitted_started_at');
            $table->dateTime('submitted_ended_at');
            $table->unsignedSmallInteger('submitted_break_minutes')->default(0);

            // The confirmation signed by the client (photo / PDF).
            $table->string('file_path');

            $table->string('status')->default('submitted'); // submitted | approved
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->text('admin_note')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_confirmations');
    }
};

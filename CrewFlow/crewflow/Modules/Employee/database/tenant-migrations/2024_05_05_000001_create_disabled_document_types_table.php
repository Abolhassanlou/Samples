<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The built-in document types (photo, passport, …) live as a constant
        // in WorkerDocumentController, not in the database — so "this company
        // doesn't want workers to see X" is recorded here as a row per HIDDEN
        // type. No row = shown (every company starts with all of them).
        Schema::create('disabled_document_types', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('disabled_document_types');
    }
};

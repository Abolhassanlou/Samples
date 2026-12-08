<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per company: the currency shown in Accounting and which columns the Excel export contains.
        Schema::create('accounting_settings', function (Blueprint $table) {
            $table->id();
            $table->string('currency', 3)->default('EUR');
            $table->json('export_columns')->nullable(); // null = all columns
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_settings');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_document_types', function (Blueprint $table) {
            // A certificate that runs out: the worker must say until when it is valid.
            $table->boolean('has_expiry')->default(false)->after('label');
        });
    }

    public function down(): void
    {
        Schema::table('custom_document_types', function (Blueprint $table) {
            $table->dropColumn('has_expiry');
        });
    }
};

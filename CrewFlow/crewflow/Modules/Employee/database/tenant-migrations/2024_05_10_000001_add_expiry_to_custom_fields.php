<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_field_definitions', function (Blueprint $table) {
            // A question whose answer lapses — "Driving licence?" — asks the
            // worker for a "valid until" date next to their answer.
            $table->boolean('has_expiry')->default(false)->after('is_required');
        });

        Schema::table('custom_field_answers', function (Blueprint $table) {
            $table->date('valid_until')->nullable()->after('value');
        });
    }

    public function down(): void
    {
        Schema::table('custom_field_answers', function (Blueprint $table) {
            $table->dropColumn('valid_until');
        });

        Schema::table('custom_field_definitions', function (Blueprint $table) {
            $table->dropColumn('has_expiry');
        });
    }
};

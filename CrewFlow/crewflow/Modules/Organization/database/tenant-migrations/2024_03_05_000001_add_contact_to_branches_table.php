<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A branch has its own phone and address (the city column stays as it is). A worker calls
        // the phone of their own branch; where a branch has none, the company's phone is used.
        Schema::table('branches', function (Blueprint $table) {
            $table->string('phone', 30)->nullable()->after('city');
            $table->string('address')->nullable()->after('phone');
        });
    }

    public function down(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->dropColumn(['phone', 'address']);
        });
    }
};

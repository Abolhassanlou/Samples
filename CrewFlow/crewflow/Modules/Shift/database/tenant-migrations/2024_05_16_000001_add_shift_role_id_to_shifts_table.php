<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The company role this shift is for ("Waiter", "Bartender" …), picked from the
        // shift_roles catalog in the event form. Optional: older shifts and shifts with a
        // free-typed group name have none. (shift_positions stays for several roles
        // sharing ONE shift's hours.)
        Schema::table('shifts', function (Blueprint $table) {
            $table->foreignId('shift_role_id')->nullable()->after('event_id')->constrained('shift_roles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shift_role_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            // draft   — being prepared; no worker sees it and nobody can be assigned yet.
            // public  — every worker who qualifies sees its shifts and can apply (the way
            //           shifts always worked).
            // private — only workers assigned to one of its shifts see it (all of its shifts).
            //
            // Events that already exist keep behaving as before, hence 'public' as the
            // column default; the API creates new ones as 'draft'.
            $table->string('visibility')->default('public')->after('requires_contract');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('visibility');
        });
    }
};

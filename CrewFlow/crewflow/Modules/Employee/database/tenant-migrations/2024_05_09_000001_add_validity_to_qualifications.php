<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('qualifications', function (Blueprint $table) {
            // Free-text grouping the company picks ("Food service", "Security"),
            // only used to keep a long list tidy.
            $table->string('category')->nullable()->after('description');
            // true  = an external credential that lapses (driving licence, first
            //         aid): granting it needs a "valid until" date.
            // false = held for good (an engineering degree, an in-house skill).
            $table->boolean('requires_expiry')->default(false)->after('category');
        });

        Schema::table('worker_qualifications', function (Blueprint $table) {
            // NULL = never expires. Once the date has passed the qualification
            // no longer counts for visibility, candidate lists or assignment —
            // the row stays so an admin can see it lapsed and renew it.
            $table->date('valid_until')->nullable()->after('granted_at');
            $table->string('note')->nullable()->after('valid_until');
        });
    }

    public function down(): void
    {
        Schema::table('worker_qualifications', function (Blueprint $table) {
            $table->dropColumn(['valid_until', 'note']);
        });

        Schema::table('qualifications', function (Blueprint $table) {
            $table->dropColumn(['category', 'requires_expiry']);
        });
    }
};

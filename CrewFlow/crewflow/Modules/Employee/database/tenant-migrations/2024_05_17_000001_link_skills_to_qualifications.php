<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Employee\Models\CustomFieldDefinition;
use Modules\Employee\Services\SkillQualificationSync;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_field_definitions', function (Blueprint $table) {
            // Skills only: must an admin confirm a worker's "yes" before it counts for
            // shifts? false (default) = it counts straight away.
            $table->boolean('requires_verification')->default(false)->after('visible_to_worker');
        });

        Schema::table('qualifications', function (Blueprint $table) {
            // The Skills question this qualification is kept in step with (NULL = a plain
            // catalog entry that predates the link). Deleting the question removes it.
            $table->foreignId('custom_field_definition_id')->nullable()->unique()->after('requires_verification')
                ->constrained('custom_field_definitions')->nullOnDelete();
        });

        // Skills already defined get their qualification now, and workers who already
        // answered "yes" get theirs.
        $sync = app(SkillQualificationSync::class);
        CustomFieldDefinition::where('category', 'skill')->get()->each(fn ($definition) => $sync->syncDefinition($definition));
    }

    public function down(): void
    {
        Schema::table('qualifications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('custom_field_definition_id');
        });

        Schema::table('custom_field_definitions', function (Blueprint $table) {
            $table->dropColumn('requires_verification');
        });
    }
};

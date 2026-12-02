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
        Schema::table('qualifications', function (Blueprint $table) {
            // A sub-branch of a skill ("Mathematic: Algebra") is a qualification of its own that
            // points at the skill's main qualification. Deleting the skill removes its branches.
            $table->foreignId('parent_qualification_id')->nullable()->after('custom_field_definition_id')
                ->constrained('qualifications')->cascadeOnDelete();
            $table->string('option_value')->nullable()->after('parent_qualification_id');
            $table->unique(['parent_qualification_id', 'option_value'], 'qualifications_parent_option_unique');
        });

        // Skills that already have options get their branches now, and workers who already
        // picked an option get the matching claim.
        $sync = app(SkillQualificationSync::class);
        CustomFieldDefinition::where('category', 'skill')->get()->each(fn ($definition) => $sync->syncDefinition($definition));
    }

    public function down(): void
    {
        Schema::table('qualifications', function (Blueprint $table) {
            $table->dropUnique('qualifications_parent_option_unique');
            $table->dropConstrainedForeignId('parent_qualification_id');
            $table->dropColumn('option_value');
        });
    }
};

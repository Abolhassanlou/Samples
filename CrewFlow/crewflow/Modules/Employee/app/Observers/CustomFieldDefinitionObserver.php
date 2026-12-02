<?php

namespace Modules\Employee\Observers;

use Modules\Employee\Models\CustomFieldDefinition;
use Modules\Employee\Services\SkillQualificationSync;

/** Skills questions and the qualification catalog stay in step — see SkillQualificationSync. */
class CustomFieldDefinitionObserver
{
    public function saved(CustomFieldDefinition $definition): void
    {
        if ($definition->wasRecentlyCreated
            || $definition->wasChanged(['category', 'label', 'field_type', 'options', 'has_expiry', 'visible_to_worker', 'requires_verification'])) {
            app(SkillQualificationSync::class)->syncDefinition($definition);
        }
    }

    public function deleting(CustomFieldDefinition $definition): void
    {
        app(SkillQualificationSync::class)->forgetDefinition($definition);
    }
}

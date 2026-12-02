<?php

namespace Modules\Employee\Observers;

use Modules\Employee\Models\CustomFieldAnswer;
use Modules\Employee\Services\SkillQualificationSync;

/** A worker's answer to a Skills question is their claim to that qualification. */
class CustomFieldAnswerObserver
{
    public function saved(CustomFieldAnswer $answer): void
    {
        app(SkillQualificationSync::class)->syncAnswer($answer);
    }

    public function deleted(CustomFieldAnswer $answer): void
    {
        app(SkillQualificationSync::class)->forgetAnswer($answer);
    }
}

<?php

namespace Modules\Employee\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QualificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $this->category,
            'requires_expiry' => (bool) $this->requires_expiry,
            'filled_by' => $this->filled_by,
            'visible_to_worker' => (bool) $this->visible_to_worker,
            'requires_verification' => (bool) $this->requires_verification,
            // Set when the qualification is a Skills question from Worker settings.
            'custom_field_definition_id' => $this->custom_field_definition_id,
            // Set on a sub-branch of a skill ("Mathematic: Algebra"): the main skill's qualification and the option.
            'parent_qualification_id' => $this->parent_qualification_id,
            'option_value' => $this->option_value,
        ];
    }
}

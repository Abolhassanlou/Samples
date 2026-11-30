<?php

namespace Modules\Employee\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomFieldAnswerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'custom_field_definition_id' => $this->custom_field_definition_id,
            'value' => $this->value,
            // Only for a question with an expiry (e.g. a driving licence).
            'valid_until' => $this->valid_until?->toDateString(),
            'is_expired' => $this->valid_until !== null && $this->valid_until->toDateString() < now()->toDateString(),
        ];
    }
}

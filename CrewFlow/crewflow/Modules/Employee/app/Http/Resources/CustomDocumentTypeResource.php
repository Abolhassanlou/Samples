<?php

namespace Modules\Employee\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomDocumentTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'key' => $this->key,
            'label' => $this->label,
            'has_expiry' => (bool) $this->has_expiry,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
        ];
    }
}

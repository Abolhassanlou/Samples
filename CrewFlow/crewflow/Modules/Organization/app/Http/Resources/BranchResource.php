<?php

namespace Modules\Organization\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BranchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'city' => $this->city,
            'phone' => $this->phone,
            'address' => $this->address,
            'is_main' => $this->is_main,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at,
        ];
    }
}

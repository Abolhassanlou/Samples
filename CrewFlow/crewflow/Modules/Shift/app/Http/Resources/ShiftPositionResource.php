<?php

namespace Modules\Shift\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShiftPositionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'shift_id' => $this->shift_id,
            'shift_role_id' => $this->shift_role_id,
            'role_name' => $this->whenLoaded('role', fn () => $this->role?->name),
            'quantity_needed' => $this->quantity_needed,
            'confirmed_count' => $this->confirmedAssignmentsCount(),
            'hourly_rate' => $this->hourly_rate,
            'required_qualifications' => $this->whenLoaded(
                'requiredQualifications',
                // Internal qualifications are never named to a worker — only staff
                // (dispatch) see the full list of what a role requires.
                fn () => $this->requiredQualifications
                    ->filter(fn ($rq) => $request->user()?->can('shifts.dispatch') || $rq->qualification?->isShownToWorkers())
                    ->values()
                    ->map(fn ($rq) => [
                        'id' => $rq->id,
                        'qualification_id' => $rq->qualification_id,
                        'qualification_name' => $rq->qualification?->name,
                    ])
            ),
        ];
    }
}

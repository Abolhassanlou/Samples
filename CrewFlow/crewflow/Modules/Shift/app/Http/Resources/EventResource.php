<?php

namespace Modules\Shift\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'client_id' => $this->client_id,
            'title' => $this->title,
            'description' => $this->description,
            'location_address' => $this->location_address,
            'location_lat' => $this->location_lat,
            'location_lng' => $this->location_lng,
            'location_type' => $this->location_type,
            'meeting_address' => $this->meeting_address,
            'meeting_minutes_before' => $this->meeting_minutes_before,
            'meeting_time' => $this->meeting_time,
            // The link is for the people who run the event (workers get it on their own confirmed shift).
            'online_link' => $this->when($request->user()?->can('shifts.dispatch'), fn () => $this->online_link),
            'online_instructions' => $this->when($request->user()?->can('shifts.dispatch'), fn () => $this->online_instructions),
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'requires_contract' => $this->requires_contract,
            'visibility' => $this->visibility,
            'shifts_count' => $this->whenCounted('shifts'),
            // Shifts not cancelled — 0 with shifts_count > 0 means the whole event is cancelled.
            'active_shifts_count' => $this->whenCounted('activeShifts'),
            // People still needed / already confirmed across the active shifts.
            'needed_total' => $this->when(isset($this->needed_total), fn () => (int) $this->needed_total),
            // Places already filled by an assignment (a worker on 3 days fills 3 places) — compare with needed_total.
            'filled_total' => $this->when(isset($this->filled_total), fn () => (int) $this->filled_total),
            'workers_count' => $this->when(isset($this->workers_count), fn () => (int) $this->workers_count),
            // Distinct workers who applied to a shift of this event and wait for an answer.
            'applicants_count' => $this->when(isset($this->applicants_count), fn () => (int) $this->applicants_count),
            'created_at' => $this->created_at,
        ];
    }
}

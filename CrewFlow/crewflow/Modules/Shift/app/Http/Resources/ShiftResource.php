<?php

namespace Modules\Shift\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShiftResource extends JsonResource
{
    private function canSeeOnlineLink(Request $request): bool
    {
        if ($this->online_link === null && $this->online_instructions === null) {
            return false;
        }

        $user = $request->user();
        if (! $user) {
            return false;
        }

        return $user->can('shifts.dispatch')
            || \Modules\Shift\Models\Assignment::where('shift_id', $this->id)
                ->where('worker_id', $user->id)
                ->where('status', 'confirmed')
                ->exists();
    }

    private function branchContact(Request $request): ?array
    {
        if (! $this->branch_id) {
            return null;
        }

        // One query per request, however many shifts the list has.
        $branches = $request->attributes->get('branch_contacts');
        if ($branches === null) {
            $branches = \Modules\Organization\Models\Branch::get(['id', 'name', 'phone', 'address'])->keyBy('id');
            $request->attributes->set('branch_contacts', $branches);
        }

        $branch = $branches->get($this->branch_id);

        return $branch ? ['id' => $branch->id, 'name' => $branch->name, 'phone' => $branch->phone, 'address' => $branch->address] : null;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            // The company role this shift is for (shift_roles catalog); null for a free-typed group.
            'shift_role_id' => $this->shift_role_id,
            'role_name' => $this->whenLoaded('role', fn () => $this->role?->name),
            // Only when eager-loaded: what the shift belongs to, so a list can show "Event: …".
            'event' => $this->whenLoaded('event', fn () => $this->event ? [
                'id' => $this->event->id,
                'title' => $this->event->title,
                'visibility' => $this->event->visibility,
            ] : null),
            'branch_id' => $this->branch_id,
            // The branch's own phone and address: a worker sees whom to call (also for another branch's shift).
            'branch' => $this->branchContact($request),
            'client_id' => $this->client_id,
            'title' => $this->title,
            'description' => $this->description,
            'location_type' => $this->location_type,
            'location_address' => $this->location_address,
            'location_lat' => $this->location_lat,
            'location_lng' => $this->location_lng,
            // Everybody meets here first (location_type = meeting_point), at meeting_at.
            'meeting_address' => $this->meeting_address,
            'meeting_at' => $this->meeting_at,
            // The link of an online event: only for the people who run it and for a worker whose
            // place on it is confirmed. has_online_link tells everybody else that there will be one.
            'has_online_link' => $this->online_link !== null,
            'online_link' => $this->canSeeOnlineLink($request) ? $this->online_link : null,
            'online_instructions' => $this->canSeeOnlineLink($request) ? $this->online_instructions : null,
            'client_contact_name' => $this->client_contact_name,
            'client_contact_phone' => $this->client_contact_phone,
            'internal_contact_name' => $this->internal_contact_name,
            'internal_contact_phone' => $this->internal_contact_phone,
            'quantity_needed' => $this->quantity_needed,
            'confirmed_count' => $this->confirmedAssignmentsCount(),
            // Assigned but not yet confirmed by the worker.
            'awaiting_count' => $this->pendingAssignmentsCount(),
            // Only populated when eager-loaded (see ShiftController) —
            // avoids an N+1 query on every shift in a list when nobody
            // actually needs the names, just the count above.
            'confirmed_workers' => $this->whenLoaded(
                'confirmedAssignments',
                fn () => $this->confirmedAssignments->map(fn ($a) => [
                    'worker_id' => $a->worker_id,
                    'name' => $a->worker?->name,
                ])
            ),
            // How many workers applied and wait for an answer — for the people who assign
            // them only (a worker must not see how many others applied).
            'applicants_count' => $this->when(
                $request->user()?->can('shifts.dispatch'),
                fn () => (int) ($this->applicants_count ?? $this->pendingInterests()->count()),
            ),
            'positions' => ShiftPositionResource::collection($this->whenLoaded('positions')),
            'rate_type' => $this->rate_type,
            'hourly_rate' => $this->hourly_rate,
            'fixed_amount' => $this->fixed_amount,
            // client_billing_rate is deliberately hidden from anyone without
            // shifts.dispatch (i.e. hidden from Workers, visible to
            // Dispatcher/Company Admin) — see the business-model doc, rule 6:
            // worker rate and client rate must never be visible to the same audience.
            'client_billing_rate' => $request->user()?->can('shifts.dispatch')
                ? $this->client_billing_rate
                : null,
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'status' => $this->status,
            'qualification_policy' => $this->qualification_policy,
            'staffing_mode' => $this->staffing_mode,
            'created_at' => $this->created_at,
        ];
    }
}

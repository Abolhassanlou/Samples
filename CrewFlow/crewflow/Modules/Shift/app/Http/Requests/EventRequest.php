<?php

namespace Modules\Shift\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isCreating = $this->isMethod('POST');

        return [
            'branch_id' => [$isCreating ? 'required' : 'sometimes', 'integer', 'exists:branches,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'title' => [$isCreating ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'location_address' => ['nullable', 'string', 'max:255'],
            'location_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'location_lng' => ['nullable', 'numeric', 'between:-180,180'],
            // The event's own start/end are worked out from its shifts when it is created.
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['sometimes', 'date', 'after:starts_at'],
            'requires_contract' => ['sometimes', 'boolean'],
            'visibility' => ['sometimes', 'in:draft,public,private'],

            // The days, only when creating — later days go through POST events/{event}/shifts.
            'shifts' => [$isCreating ? 'required' : 'prohibited', 'array', 'min:1', 'max:366'],
            ...self::shiftRules(),
        ];
    }

    /**
     * What every shift of an event is created from: the days themselves and the
     * defaults they share (headcount, pay, qualification policy, staffing mode).
     */
    public static function shiftRules(): array
    {
        return [
            'shifts.*.starts_at' => ['required', 'date'],
            'shifts.*.ends_at' => ['required', 'date', 'after:shifts.*.starts_at'],
            'shifts.*.quantity_needed' => ['sometimes', 'integer', 'min:1'],
            // A day can carry its own group of workers — "Guards 08–16", "Drivers 14–22" are
            // separate shifts of the same event, each with its own title, pay and requirements.
            'shifts.*.title' => ['nullable', 'string', 'max:255'],
            // The company role this day/group is for (shift_roles catalog).
            'shifts.*.shift_role_id' => ['nullable', 'integer', 'exists:shift_roles,id'],
            // A day's own notes ("dress code black today"); without it the shift takes the event's description.
            'shifts.*.description' => ['nullable', 'string'],
            'shifts.*.hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'shifts.*.fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'shifts.*.qualification_ids' => ['sometimes', 'array'],
            'shifts.*.qualification_ids.*' => ['integer', 'exists:qualifications,id'],

            'quantity_needed' => ['sometimes', 'integer', 'min:1'],
            'location_type' => ['sometimes', 'in:on_site,online'],
            'rate_type' => ['sometimes', 'in:hourly,fixed'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'client_billing_rate' => ['nullable', 'numeric', 'min:0'],
            'qualification_policy' => ['sometimes', 'in:strict,override,warn'],
            'staffing_mode' => ['sometimes', 'in:open,assign'],
        ];
    }
}

<?php

namespace Modules\Shift\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Setting\Models\CompanySettings;

class EventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isCreating = $this->isMethod('POST');
        $settings = CompanySettings::current();
        $type = $this->input('location_type', 'on_site');

        return [
            'branch_id' => [$isCreating ? 'required' : 'sometimes', 'integer', 'exists:branches,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'title' => [$isCreating ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            // The company decides whether an event needs an address (an online event never does).
            'location_address' => [
                Rule::requiredIf(fn () => $isCreating && $settings->event_requires_address && $type !== 'online'),
                'nullable', 'string', 'max:255',
            ],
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

            // Where it happens: on_site (the worker goes there), meeting_point (everybody meets
            // first, at a time that is not the start) or online. Only the kinds the company allows.
            'location_type' => ['sometimes', Rule::in($settings->enabledLocationTypes())],
            'meeting_address' => ['nullable', 'string', 'max:255'],
            // "N minutes before the start" — or an exact time of day.
            'meeting_minutes_before' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'meeting_time' => ['nullable', 'date_format:H:i'],
            'online_link' => ['nullable', 'url:http,https', 'max:500'],
            'online_instructions' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            // Whenever the kind of place is sent (creating, or changing it) its details must come with it.
            if (! $this->isMethod('POST') && ! $this->has('location_type')) {
                return;
            }

            $type = $this->input('location_type', 'on_site');

            if ($type === 'meeting_point') {
                if (! $this->filled('meeting_address')) {
                    $v->errors()->add('meeting_address', 'Where does everybody meet? Enter the meeting address.');
                }
                if ($this->input('meeting_minutes_before') === null && ! $this->filled('meeting_time')) {
                    $v->errors()->add('meeting_time', 'When does everybody meet? Enter minutes before the start, or a time.');
                }
            }

            if ($type === 'online' && ! $this->filled('online_link')) {
                $v->errors()->add('online_link', 'Enter the link to the online event.');
            }
        });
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
            'rate_type' => ['sometimes', 'in:hourly,fixed'],
            'hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0'],
            'client_billing_rate' => ['nullable', 'numeric', 'min:0'],
            'qualification_policy' => ['sometimes', 'in:strict,override,warn'],
            'staffing_mode' => ['sometimes', 'in:open,assign'],
        ];
    }
}

<?php

namespace Modules\Setting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompanySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'default_recurrence_mode' => ['sometimes', 'in:auto_continue,reconfirm_each_time'],
            'shift_completion_mode' => ['sometimes', 'in:document_signature,button_confirm'],
            'shift_visibility_mode' => ['sometimes', 'in:hide_unqualified,show_disabled'],
            'warning_hour_threshold' => ['nullable', 'integer', 'min:0'],
            'warning_income_threshold' => ['nullable', 'numeric', 'min:0'],
            'gps_checkin_required' => ['sometimes', 'boolean'],
            // null = keep team chats forever, 0 = delete when the event ends, N = N days after.
            'team_chat_retention_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            // Which kinds of place events can have, and whether an event needs an address.
            'event_location_types' => ['sometimes', 'array', 'min:1'],
            'event_location_types.*' => ['in:on_site,meeting_point,online', 'distinct'],
            'event_requires_address' => ['sometimes', 'boolean'],
        ];
    }
}

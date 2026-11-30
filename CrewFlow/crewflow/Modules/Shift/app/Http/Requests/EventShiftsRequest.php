<?php

namespace Modules\Shift\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** More days for an event that already exists. */
class EventShiftsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'shifts' => ['required', 'array', 'min:1', 'max:366'],
            ...EventRequest::shiftRules(),
        ];
    }
}

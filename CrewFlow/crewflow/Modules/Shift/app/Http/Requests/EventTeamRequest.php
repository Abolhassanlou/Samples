<?php

namespace Modules\Shift\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EventTeamRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'date' => [$creating ? 'required' : 'prohibited', 'date_format:Y-m-d'],
            'name' => ['nullable', 'string', 'max:60'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:99'],
            'note' => ['nullable', 'string', 'max:1000'],
            'leader_id' => ['nullable', 'integer', 'exists:users,id'],
        ];
    }
}

<?php

namespace Modules\Employee\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Employee\Models\CustomFieldDefinition;

class CustomFieldDefinitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isCreating = $this->isMethod('POST');

        return [
            'category' => [$isCreating ? 'required' : 'sometimes', 'in:'.implode(',', CustomFieldDefinition::CATEGORIES)],
            'key' => [$isCreating ? 'required' : 'sometimes', 'string', 'max:100', 'alpha_dash', 'unique:custom_field_definitions,key,'.$this->route('customField')?->id],
            'label' => [$isCreating ? 'required' : 'sometimes', 'string', 'max:255'],
            'field_type' => [$isCreating ? 'required' : 'sometimes', 'in:text,number,boolean,select,multi_select,date'],
            'options' => ['nullable', 'array'],
            'options.*' => ['string'],
            'is_required' => ['sometimes', 'boolean'],
            'has_expiry' => ['sometimes', 'boolean'],
            'visible_to_worker' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}

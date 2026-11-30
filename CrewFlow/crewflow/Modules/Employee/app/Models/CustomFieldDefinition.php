<?php

namespace Modules\Employee\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A company-defined question — e.g. "Shoe size" (select) or "Has manual
 * driving license?" (boolean). `category` is the profile section it is shown
 * in — see CATEGORIES.
 * See this module's README for the full rationale (personal_info/skill
 * questions vary company to company, so they can't be hardcoded columns).
 */
class CustomFieldDefinition extends Model
{
    /**
     * Where on a worker's profile a question appears: under the built-in
     * Personal details, Address or Bank details form, or in the Skills
     * section. `personal_info` is the original name for Personal details and
     * is kept so existing rows need no migration; changing a question's
     * category later moves it without touching anyone's answers.
     */
    public const CATEGORIES = ['personal_info', 'address', 'bank', 'skill'];

    protected $table = 'custom_field_definitions';

    protected $fillable = [
        'category',
        'key',
        'label',
        'field_type',
        'options',
        'is_required',
        'has_expiry',
        'visible_to_worker',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_required' => 'boolean',
            'has_expiry' => 'boolean',
            'visible_to_worker' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function answers(): HasMany
    {
        return $this->hasMany(CustomFieldAnswer::class);
    }
}

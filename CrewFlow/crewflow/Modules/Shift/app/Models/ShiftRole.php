<?php

namespace Modules\Shift\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A dynamic, company-defined catalog of position types within a shift
 * (e.g. "Driver", "Coordinator", "Team Lead") — deliberately NOT a fixed
 * enum, matching the same philosophy as Employee's Qualification catalog:
 * every company defines its own roles, nothing is hardcoded.
 */
class ShiftRole extends Model
{
    protected $table = 'shift_roles';

    protected $fillable = [
        'name',
        'description',
    ];

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class, 'shift_role_id');
    }
}

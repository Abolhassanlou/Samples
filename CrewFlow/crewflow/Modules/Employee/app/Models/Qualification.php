<?php

namespace Modules\Employee\Models;

use Illuminate\Database\Eloquent\Model;

class Qualification extends Model
{
    protected $table = 'qualifications';

    protected $fillable = [
        'name',
        'description',
        'category',
        'requires_expiry',
        'filled_by',
        'visible_to_worker',
        'requires_verification',
        'custom_field_definition_id',
        'parent_qualification_id',
        'option_value',
    ];

    protected function casts(): array
    {
        return [
            'requires_expiry' => 'boolean',
            'visible_to_worker' => 'boolean',
            'requires_verification' => 'boolean',
        ];
    }

    public function isFilledByWorker(): bool
    {
        return $this->filled_by === 'worker';
    }

    /** May a worker see this one at all — by name, on their profile or in a shift's requirements? */
    public function isShownToWorkers(): bool
    {
        return $this->isFilledByWorker() || $this->visible_to_worker;
    }

    /** Scope: what a worker may see (the same rule as isShownToWorkers). */
    public function scopeShownToWorkers($query)
    {
        return $query->where(fn ($q) => $q->where('filled_by', 'worker')->orWhere('visible_to_worker', true));
    }
}

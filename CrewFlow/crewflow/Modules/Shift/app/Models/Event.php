<?php

namespace Modules\Shift\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Client\Models\Client;
use Modules\Organization\Models\Branch;

/**
 * `visibility` decides who sees the event's shifts:
 *   draft   — nobody but the admins; no one can be assigned yet.
 *   public  — every worker who qualifies (the normal shift rules), and may apply.
 *   private — only workers assigned to one of its shifts, and then ALL of its shifts.
 * See ShiftVisibility.
 *
 * Groups multiple Shifts under one big occasion sharing a client/location
 * (e.g. a wedding needing separate Shifts for drivers and guards, each
 * with their own precise time window). Optional — a Shift doesn't need
 * an Event to exist.
 *
 * `requires_contract`: when true, assigning a worker to any Shift under
 * this Event automatically creates an Employee-module `EmploymentContract`
 * (contract_type: assignment_notice — Überlassungsmitteilung) for them,
 * pending their signature. See AssignmentController::store().
 */
class Event extends Model
{
    protected $table = 'events';

    protected $fillable = [
        'branch_id',
        'client_id',
        'title',
        'description',
        'location_address',
        'location_lat',
        'location_lng',
        'starts_at',
        'ends_at',
        'requires_contract',
        'visibility',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'location_lat' => 'decimal:7',
            'location_lng' => 'decimal:7',
            'requires_contract' => 'boolean',
        ];
    }

    public const DRAFT = 'draft';

    public const PUBLIC = 'public';

    public const PRIVATE = 'private';

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    /** Shifts that still happen (not cancelled). */
    public function activeShifts(): HasMany
    {
        return $this->hasMany(Shift::class)->where('status', '!=', 'cancelled');
    }

    public function transportGroups(): HasMany
    {
        return $this->hasMany(TransportGroup::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(EventTeam::class)->orderBy('date')->orderBy('position')->orderBy('id');
    }

    public function branchAccess(): HasMany
    {
        return $this->hasMany(EventBranchAccess::class);
    }

    public function workerAccess(): HasMany
    {
        return $this->hasMany(EventWorkerAccess::class);
    }
}

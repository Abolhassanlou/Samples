<?php

namespace Modules\Shift\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Client\Models\Client;
use Modules\Organization\Models\Branch;

/**
 * A posted piece of work a company needs filled. Optionally belongs to
 * an Event (grouping) and/or has role-specific ShiftPosition breakdowns
 * — both fully optional, so every Shift created before these existed
 * keeps working exactly as before (plain quantity_needed, no roles).
 *
 * `qualification_policy`: three states, not a single override flag —
 * `strict` (default, the normal ShiftVisibility hide-rule), `override`
 * (a deliberate staffing-shortage escape hatch — bypasses the
 * qualification check entirely, no warning, everyone sees it), or
 * `warn` (also visible to everyone regardless of qualification, and
 * they can act — but a dispatcher reviewing that worker's interest/
 * assignment sees a flag that this specific one doesn't actually meet
 * the requirement — see `ShiftVisibility::workerQualifies()`).
 *
 * `staffing_mode`: `open` (default) — workers browse and apply, a
 * dispatcher picks from the applicants; `assign` — the dispatcher picks
 * the people (see ShiftCandidates) and each one confirms. An `assign`
 * shift is hidden from every worker who isn't assigned to it.
 */
class Shift extends Model
{
    protected $table = 'shifts';

    protected $fillable = [
        'event_id',
        'shift_role_id',
        'branch_id',
        'client_id',
        'title',
        'description',
        'location_type',
        'location_address',
        'location_lat',
        'location_lng',
        'meeting_address',
        'meeting_at',
        'online_link',
        'online_instructions',
        'client_contact_name',
        'client_contact_phone',
        'internal_contact_name',
        'internal_contact_phone',
        'quantity_needed',
        'rate_type',
        'hourly_rate',
        'fixed_amount',
        'client_billing_rate',
        'starts_at',
        'ends_at',
        'status',
        'qualification_policy',
        'staffing_mode',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'meeting_at' => 'datetime',
            'hourly_rate' => 'decimal:2',
            'fixed_amount' => 'decimal:2',
            'client_billing_rate' => 'decimal:2',
            'location_lat' => 'decimal:7',
            'location_lng' => 'decimal:7',
        ];
    }

    /** The company role (from the shift_roles catalog) this shift is for, if one was picked. */
    public function role(): BelongsTo
    {
        return $this->belongsTo(ShiftRole::class, 'shift_role_id');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function interests(): HasMany
    {
        return $this->hasMany(ShiftInterest::class);
    }

    /** Workers who applied and are still waiting for an answer (pending, or on the waiting list). */
    public function pendingInterests(): HasMany
    {
        return $this->hasMany(ShiftInterest::class)->whereIn('status', ['pending', 'waitlisted']);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }

    /**
     * Just the confirmed ones — eager-loadable with .worker, unlike
     * confirmedAssignmentsCount() below (a plain query, not a relation).
     * Used so the admin Shifts list can show who's actually confirmed
     * for each shift without a click-through per row.
     */
    public function confirmedAssignments(): HasMany
    {
        return $this->assignments()->where('status', 'confirmed');
    }

    public function positions(): HasMany
    {
        return $this->hasMany(ShiftPosition::class);
    }

    public function requiredQualifications(): HasMany
    {
        return $this->hasMany(ShiftQualification::class);
    }

    /**
     * Only the shift-wide requirements (shift_position_id IS NULL) — the
     * only kind that applies to a Shift with no positions at all. See
     * ShiftPosition::requiredQualifications() for the per-role kind.
     */
    public function shiftLevelQualifications(): HasMany
    {
        return $this->requiredQualifications()->whereNull('shift_position_id');
    }

    public function hasPositions(): bool
    {
        return $this->positions()->exists();
    }

    /**
     * Re-derive the staffing status from the live assignments:
     *
     *   open                   nobody assigned (removed ones don't count)
     *   awaiting_confirmation  someone is assigned but nobody has confirmed yet
     *   partially_filled       at least one confirmed, headcount not reached
     *   filled                 headcount reached with confirmed workers
     *
     * Only touches those four — a shift that is in progress, completed or
     * cancelled keeps its status. Call after anything that adds, removes,
     * confirms or resets an assignment.
     */
    public function syncStatus(): void
    {
        if (! in_array($this->status, ['open', 'awaiting_confirmation', 'partially_filled', 'filled'], true)) {
            return;
        }

        if ($this->isFull()) {
            $next = 'filled';
        } elseif ($this->confirmedAssignmentsCount() > 0) {
            $next = 'partially_filled';
        } elseif ($this->pendingAssignmentsCount() > 0) {
            $next = 'awaiting_confirmation';
        } else {
            $next = 'open';
        }

        if ($next !== $this->status) {
            $this->update(['status' => $next]);
        }
    }

    /** Assigned, but the worker hasn't confirmed yet. */
    public function pendingAssignmentsCount(): int
    {
        return $this->assignments()->where('status', 'pending_worker_confirmation')->count();
    }

    public function confirmedAssignmentsCount(): int
    {
        return $this->assignments()->where('status', 'confirmed')->count();
    }

    /**
     * When this Shift has role-specific positions, it's full only once
     * EVERY position is full. Otherwise, falls back to the plain
     * quantity_needed count (legacy behavior).
     */
    public function isFull(): bool
    {
        if ($this->hasPositions()) {
            return $this->positions()->get()->every(fn (ShiftPosition $position) => $position->isFull());
        }

        return $this->confirmedAssignmentsCount() >= $this->quantity_needed;
    }
}

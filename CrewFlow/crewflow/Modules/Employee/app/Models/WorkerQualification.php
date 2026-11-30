<?php

namespace Modules\Employee\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Authentication\Models\User;

/**
 * A qualification actually granted to a worker. Per the project's rule,
 * granting ALWAYS requires a human admin action — never automatic just
 * because a document of the right type was uploaded (see `source`).
 */
class WorkerQualification extends Model
{
    protected $table = 'worker_qualifications';

    protected $fillable = [
        'worker_id',
        'qualification_id',
        'source', // document_verified | company_granted | self_declared
        'supporting_document_id',
        'granted_by',
        'granted_at',
        'valid_until',
        'note',
        'is_verified',
        'verified_by',
        'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'granted_at' => 'datetime',
            'valid_until' => 'date',
            'is_verified' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    /**
     * Held on `$date` (default today): no end date, or the end date has not
     * passed — "valid until" is the last good day, inclusive. Everything that
     * decides who may be offered or assigned a shift uses this, so a lapsed
     * licence stops counting without anyone having to remove it.
     */
    public function scopeValidOn(Builder $query, $date = null): Builder
    {
        $day = Carbon::parse($date ?? now())->toDateString();

        // Counts only once verified: a worker's own claim waits for an admin
        // (unless the skill is set not to need that) — see Qualification::requires_verification.
        return $query->where('is_verified', true)
            ->where(fn (Builder $q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $day));
    }

    /** Verified and not past its end date on `$date` — the test every shift check uses. */
    public function isValidOn($date = null): bool
    {
        return $this->is_verified && ! $this->hasLapsed($date);
    }

    /** The end date alone: has it passed? (A claim awaiting verification can still be lapsed.) */
    public function hasLapsed($date = null): bool
    {
        return $this->valid_until !== null
            && $this->valid_until->toDateString() < Carbon::parse($date ?? now())->toDateString();
    }

    /** A worker's own claim an admin has not verified yet. */
    public function awaitsVerification(): bool
    {
        return ! $this->is_verified;
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }

    public function qualification(): BelongsTo
    {
        return $this->belongsTo(Qualification::class);
    }

    public function supportingDocument(): BelongsTo
    {
        return $this->belongsTo(WorkerDocument::class, 'supporting_document_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}

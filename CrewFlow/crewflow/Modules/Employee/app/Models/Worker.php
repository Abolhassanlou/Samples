<?php

namespace Modules\Employee\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Authentication\Models\User;

/**
 * Purely personal/legal facts about the person — NOT their employment
 * relationship or contract (see CompanyWorker/EmploymentContract for
 * that). This split is deliberate: contract terms change over time and
 * have their own history, while a person's identity/documents/work
 * authorization don't get rewritten every time a new contract starts.
 * One-to-one with User.
 */
class Worker extends Model
{
    protected $table = 'workers';

    protected $fillable = [
        'user_id',
        'first_name',
        'last_name',
        'date_of_birth',
        'gender',
        'marital_status',
        'nationality',
        'native_language',
        'social_security_number',
        'german_language_level',
        'languages_spoken',
        'street',
        'house_number',
        'postal_code',
        'city',
        'country',
        'residence_type',
        'bank_name',
        'bank_account_holder_name',
        'iban',
        'bic',
        'status',
        'work_authorization_status',
        'work_authorization_type',
        'work_authorization_expiry_date',
        // Set/cleared only by WorkerController::update — never by a request body
        // (WorkerRequest has no rule for it, so validated() can't carry it).
        'work_authorization_change',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'languages_spoken' => 'array',
            'work_authorization_expiry_date' => 'date',
            'work_authorization_change' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function companyWorker(): HasOne
    {
        return $this->hasOne(CompanyWorker::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(WorkerDocument::class, 'worker_id', 'user_id');
    }

    /** Only the qualifications still valid today (see WorkerQualification::scopeValidOn). */
    public function validQualifications(): HasMany
    {
        return $this->qualifications()->validOn();
    }

    public function qualifications(): HasMany
    {
        return $this->hasMany(WorkerQualification::class, 'worker_id', 'user_id');
    }

    public function availability(): HasMany
    {
        return $this->hasMany(WorkerAvailability::class, 'worker_id', 'user_id');
    }
}

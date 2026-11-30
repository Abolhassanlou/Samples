<?php

namespace Modules\Shift\Services;

use Modules\Employee\Models\Worker;

/**
 * The actual gate on Shift assignment (see AssignmentController::store).
 * A worker is only assignable if ALL of these hold:
 *
 * 1. Worker.status is "active" (not pending/inactive/blocked)
 * 2. work_authorization_status is "valid" or "not_required"
 * 3. work_authorization_expiry_date, if set, has NOT already passed — it is
 *    valid THROUGH the end of that day (a document "expiring on the 23rd" is
 *    still good on the 23rd, and is only refused from the 24th), the same
 *    rule WorkerDirectoryController's ?eligible=1 filter and the
 *    ExpireWorkAuthorizations command already used. This check used to be
 *    isPast(), which on a date-only value is true from 00:00:01 of the
 *    expiry day itself — so the directory listed someone as assignable that
 *    the Assign button then refused —
 *    checked independently of #2 as a safety net: an admin can forget
 *    to flip status to "expired" the day a document actually lapses,
 *    and this catches that regardless of what status still says. Also
 *    applies when status is "not_required" — a passport/ID still
 *    expires even for an EU/EEA/Swiss/Austrian citizen who needs no
 *    visa (see PersonalDetailsForm.vue in worker-portal), so an expiry
 *    date on file always matters once it's in the past, whatever the
 *    reason a date was recorded in the first place.
 * 4. their CompanyWorker.status is "active"
 * 5. they have at least one EmploymentContract that is currently active
 *    (status=active AND not past its end_date) — see
 *    EmploymentContract::isCurrentlyActive()
 *
 * This is deliberately strict — no fallback for a worker with no Worker/
 * CompanyWorker/contract record at all; they're simply not assignable
 * until an admin sets them up properly.
 */
class WorkerEligibility
{
    public static function isAssignable(int $userId): bool
    {
        $worker = Worker::with('companyWorker.contracts')->where('user_id', $userId)->first();

        return $worker !== null && self::isAssignableWorker($worker);
    }

    /**
     * The same rule for a Worker that is already loaded (with
     * `companyWorker.contracts`) — what ShiftCandidates uses to check a whole
     * list without a query per person. isAssignable() above is just this plus
     * the lookup, so the two can never drift apart.
     */
    public static function isAssignableWorker(Worker $worker): bool
    {
        if ($worker->status !== 'active') {
            return false;
        }

        if (! in_array($worker->work_authorization_status, ['valid', 'not_required'], true)) {
            return false;
        }

        if ($worker->work_authorization_expiry_date && $worker->work_authorization_expiry_date->lt(today())) {
            return false;
        }

        $companyWorker = $worker->companyWorker;

        if (! $companyWorker || $companyWorker->status !== 'active') {
            return false;
        }

        return $companyWorker->contracts->contains(fn ($contract) => $contract->isCurrentlyActive());
    }
}

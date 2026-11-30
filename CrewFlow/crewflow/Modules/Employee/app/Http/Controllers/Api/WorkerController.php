<?php

namespace Modules\Employee\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Authentication\Models\User;
use Modules\Core\Traits\ApiResponse;
use Modules\Employee\Http\Requests\WorkerRequest;
use Modules\Employee\Http\Resources\WorkerResource;
use Modules\Employee\Models\Worker;

/**
 * A worker can view their own record; only users.manage can view/edit
 * anyone else's, or set status/work_authorization_status (a worker CAN
 * self-report their own work_authorization_type/expiry_date claim —
 * see update()'s docblock). This deliberately does NOT touch employment
 * relationship (CompanyWorker) or contract (EmploymentContract) data —
 * see those controllers instead.
 */
class WorkerController extends Controller
{
    use ApiResponse;

    public function show(Request $request, User $user)
    {
        abort_unless($request->user()->id === $user->id || $request->user()->can('users.manage'), 403);

        $worker = Worker::firstOrCreate(['user_id' => $user->id]);

        return $this->success(new WorkerResource($worker));
    }

    /**
     * A worker editing their own record can touch personal facts AND
     * now their own claimed work_authorization_type/expiry_date too —
     * e.g. "I have an Austrian passport" or "I have a Rot-Weiß-Rot Karte
     * expiring on X". This is just their OWN CLAIM, not a verified fact:
     * `status` and `work_authorization_status` stay stripped out unless
     * the requester has users.manage, so a worker can never self-approve
     * their own work authorization or activate themselves — an admin
     * still has to look at the uploaded passport/permit document (see
     * the Documents system) and set work_authorization_status
     * themselves before this worker becomes assignable
     * (WorkerEligibility gates on that status, never on the type/expiry
     * claim alone).
     *
     * Changing that claim also withdraws the confirmation: if a worker's
     * own request changes work_authorization_type or
     * work_authorization_expiry_date to something different from what's
     * stored, work_authorization_status goes back to `pending`, whatever
     * it was (valid, not_required, expired, rejected). Without this a
     * worker an admin had verified against an old passport could move the
     * expiry date years ahead and stay assignable on a date nobody had
     * checked. Re-sending the SAME values — which the profile form does on
     * every save, whatever the person actually edited — changes nothing.
     * An admin's own edits never reset it; they set the status explicitly.
     *
     * Alongside the reset, `work_authorization_change` records that it was
     * the worker who changed it, when, and what the admin had last
     * confirmed (status, type, expiry), so the reviewer can see what moved
     * instead of just "pending". It's only written when a confirmation is
     * actually withdrawn; a further edit while already waiting keeps the
     * ORIGINAL snapshot and just refreshes the time; a worker's very first
     * claim (nothing was ever confirmed) records nothing. It's cleared when
     * an admin changes the status — judged by the status actually differing
     * from what's stored, because admin-panel sends the whole worker,
     * status included, on every save, so "the key was present" would wipe
     * it whenever an admin merely fixed a typo.
     *
     * `bank_account_holder_name` should match the worker's own name in
     * practice, but that's deliberately just a note shown on the
     * frontend, not a hard backend check — real legal names have enough
     * variation (diacritics, middle names, order, joint accounts) that
     * an automated match kept producing false rejections.
     */
    public function update(WorkerRequest $request, User $user)
    {
        $isSelf = $request->user()->id === $user->id;
        abort_unless($isSelf || $request->user()->can('users.manage'), 403);

        $data = $request->validated();
        $isSelfService = $isSelf && ! $request->user()->can('users.manage');
        if ($isSelfService) {
            unset($data['status'], $data['work_authorization_status']);
        }

        $worker = Worker::firstOrCreate(['user_id' => $user->id]);

        if ($isSelfService && $this->changesWorkAuthorizationClaim($worker, $data)) {
            if ($worker->work_authorization_status !== 'pending') {
                $data['work_authorization_change'] = [
                    'at' => now()->toIso8601String(),
                    'previous' => [
                        'status' => $worker->work_authorization_status,
                        'type' => $worker->work_authorization_type,
                        'expiry_date' => $worker->work_authorization_expiry_date?->toDateString(),
                    ],
                ];
                $data['work_authorization_status'] = 'pending';
            } elseif ($worker->work_authorization_change) {
                $data['work_authorization_change'] = [...$worker->work_authorization_change, 'at' => now()->toIso8601String()];
            }
        }

        // An admin deciding (the status ends up different) closes the review.
        if (! $isSelfService
            && array_key_exists('work_authorization_status', $data)
            && $data['work_authorization_status'] !== $worker->work_authorization_status) {
            $data['work_authorization_change'] = null;
        }

        $worker->update($data);

        return $this->success(new WorkerResource($worker), 'Worker updated');
    }

    /**
     * Does this request move the worker's claimed type or expiry date away
     * from what's stored? Only keys actually present count (a partial
     * update that doesn't mention them changes nothing), and values are
     * compared normalised — null and an empty string are the same "not
     * set", surrounding spaces don't matter, and a date is compared as a
     * calendar day however the client formatted it — so re-sending
     * identical values is never a change.
     */
    private function changesWorkAuthorizationClaim(Worker $worker, array $data): bool
    {
        if (array_key_exists('work_authorization_type', $data)
            && trim((string) $worker->work_authorization_type) !== trim((string) $data['work_authorization_type'])) {
            return true;
        }

        if (array_key_exists('work_authorization_expiry_date', $data)) {
            $stored = $worker->work_authorization_expiry_date?->toDateString();
            $incoming = ($data['work_authorization_expiry_date'] === null || $data['work_authorization_expiry_date'] === '')
                ? null
                : Carbon::parse($data['work_authorization_expiry_date'])->toDateString();

            if ($stored !== $incoming) {
                return true;
            }
        }

        return false;
    }
}

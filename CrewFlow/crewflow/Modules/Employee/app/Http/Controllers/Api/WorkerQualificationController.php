<?php

namespace Modules\Employee\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Authentication\Models\User;
use Modules\Core\Traits\ApiResponse;
use Modules\Employee\Http\Resources\WorkerQualificationResource;
use Modules\Employee\Models\Qualification;
use Modules\Employee\Models\WorkerQualification;

/**
 * Authorization for every action here is handled at the route level
 * (permission:qualifications.manage).
 *
 * Only covers the "company_granted" path (e.g. after in-house training) —
 * the "document_verified" path happens via WorkerDocumentController::review(),
 * which creates one of these records when a document is approved and the
 * admin links it to a qualification.
 */
class WorkerQualificationController extends Controller
{
    use ApiResponse;

    /**
     * The worker themself, or someone whose job involves qualifications:
     * users.manage, shifts.dispatch (the directory lists them anyway) or
     * qualifications.manage (who grants them). Previously open to any
     * logged-in user — same gap as availability's index; no frontend calls
     * this GET (admin-panel only POSTs a grant), so closing it breaks nothing.
     */
    public function index(Request $request, User $user)
    {
        abort_unless(
            $request->user()->id === $user->id
                || $request->user()->can('users.manage')
                || $request->user()->can('shifts.dispatch')
                || $request->user()->can('qualifications.manage'),
            403
        );

        $query = WorkerQualification::where('worker_id', $user->id)
            ->with(['qualification', 'grantedBy', 'verifiedBy']);

        // The worker themselves only see what the company lets them see: what
        // they declared, and company-granted ones not marked internal.
        $isStaff = $request->user()->can('users.manage')
            || $request->user()->can('shifts.dispatch')
            || $request->user()->can('qualifications.manage');

        if (! $isStaff) {
            $query->whereHas('qualification', fn ($q) => $q->shownToWorkers());
        }

        $qualifications = $query->get();

        return $this->success(WorkerQualificationResource::collection($qualifications));
    }

    public function store(Request $request, User $user)
    {
        $data = $request->validate([
            'qualification_id' => ['required', 'integer', 'exists:qualifications,id'],
            'valid_until' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $qualification = Qualification::findOrFail($data['qualification_id']);
        $validUntil = $this->validUntilFor($qualification, $data['valid_until'] ?? null);

        if ($validUntil === false) {
            return $this->error("'{$qualification->name}' expires — enter the date it is valid until.", 422);
        }

        $existing = WorkerQualification::where('worker_id', $user->id)
            ->where('qualification_id', $qualification->id)
            ->first();

        if ($existing) {
            return $this->error(
                match (true) {
                    $existing->hasLapsed() => 'This worker\'s qualification has expired — renew it with a new valid-until date instead of granting it again.',
                    $existing->awaitsVerification() => 'The worker declared this qualification themselves — verify it instead of granting it again.',
                    default => 'This worker already has this qualification.',
                },
                422
            );
        }

        $workerQualification = WorkerQualification::create([
            'worker_id' => $user->id,
            'qualification_id' => $qualification->id,
            'source' => 'company_granted',
            'granted_by' => $request->user()->id,
            'granted_at' => now(),
            'valid_until' => $validUntil,
            'note' => $data['note'] ?? null,
        ]);

        return $this->success(new WorkerQualificationResource($workerQualification->load(['qualification', 'grantedBy', 'verifiedBy'])), 'Qualification granted', 201);
    }

    /**
     * A worker declaring the qualifications they fill in themselves — "Driving
     * licence: yes, valid until …". Sent like the custom-question answers: every
     * worker-fillable qualification the form shows, each with has true/false.
     *
     *  - Only qualifications set to be filled by the worker can be declared; one
     *    the company already granted (or verified from a document) is left alone.
     *  - A claim counts for shifts straight away or waits for an admin, as the
     *    qualification is set (requires_verification). A new claim, or a new
     *    valid-until date, starts that again.
     *  - `has: false` withdraws the worker's own claim.
     *
     * The worker themselves, or users.manage on their behalf.
     */
    public function selfDeclare(Request $request, User $user)
    {
        abort_unless($request->user()->id === $user->id || $request->user()->can('users.manage'), 403);

        $data = $request->validate([
            'declarations' => ['required', 'array'],
            'declarations.*.qualification_id' => ['required', 'integer', 'exists:qualifications,id'],
            'declarations.*.has' => ['required', 'boolean'],
            'declarations.*.valid_until' => ['nullable', 'date'],
        ]);

        $qualifications = Qualification::whereIn('id', collect($data['declarations'])->pluck('qualification_id'))->get()->keyBy('id');
        $errors = [];

        foreach ($data['declarations'] as $i => $d) {
            $q = $qualifications->get($d['qualification_id']);

            if (! $q->isFilledByWorker()) {
                $errors["declarations.{$i}.qualification_id"] = "'{$q->name}' is recorded by your company, not by you.";
            } elseif ($d['has'] && $q->requires_expiry && empty($d['valid_until'])) {
                $errors["declarations.{$i}.valid_until"] = "{$q->name}: enter the date it is valid until.";
            }
        }

        if ($errors) {
            return response()->json(['message' => reset($errors), 'errors' => array_map(fn ($m) => [$m], $errors)], 422);
        }

        foreach ($data['declarations'] as $d) {
            $q = $qualifications->get($d['qualification_id']);
            $row = WorkerQualification::where('worker_id', $user->id)->where('qualification_id', $q->id)->first();

            // Granted or verified by the company: not the worker's to change.
            if ($row && $row->source !== 'self_declared') {
                continue;
            }

            if (! $d['has']) {
                $row?->delete();

                continue;
            }

            $validUntil = $q->requires_expiry ? Carbon::parse($d['valid_until'])->toDateString() : null;
            $changed = ! $row || ($row->valid_until?->toDateString() !== $validUntil);

            if (! $row) {
                $row = new WorkerQualification(['worker_id' => $user->id, 'qualification_id' => $q->id]);
            }

            $row->fill([
                'source' => 'self_declared',
                'granted_by' => $row->granted_by ?? $user->id,
                'granted_at' => $row->granted_at ?? now(),
                'valid_until' => $validUntil,
            ]);

            // A new claim or a new date has to be (re)checked; an unchanged one keeps its status.
            if ($changed) {
                $row->is_verified = ! $q->requires_verification;
                $row->verified_by = null;
                $row->verified_at = null;
            }

            $row->save();
        }

        $query = WorkerQualification::where('worker_id', $user->id)->with(['qualification', 'grantedBy', 'verifiedBy']);

        if (! $request->user()->can('users.manage')) {
            $query->whereHas('qualification', fn ($q) => $q->shownToWorkers());
        }

        return $this->success(WorkerQualificationResource::collection($query->get()), 'Qualifications saved');
    }

    /** An admin checks a worker's own claim (e.g. has seen the licence) — from now on it counts for shifts. */
    public function verify(Request $request, User $user, WorkerQualification $workerQualification)
    {
        abort_unless($workerQualification->worker_id === $user->id, 404);

        $workerQualification->update([
            'is_verified' => true,
            'verified_by' => $request->user()->id,
            'verified_at' => now(),
        ]);

        return $this->success(new WorkerQualificationResource($workerQualification->load(['qualification', 'grantedBy', 'verifiedBy'])), 'Qualification verified');
    }

    /** Renew (new valid-until date) or re-word the note of a granted qualification. */
    public function update(Request $request, User $user, WorkerQualification $workerQualification)
    {
        abort_unless($workerQualification->worker_id === $user->id, 404);

        $data = $request->validate([
            'valid_until' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $qualification = $workerQualification->qualification;
        $validUntil = $this->validUntilFor($qualification, $data['valid_until'] ?? null);

        if ($validUntil === false) {
            return $this->error("'{$qualification->name}' expires — enter the date it is valid until.", 422);
        }

        $workerQualification->update([
            'valid_until' => $validUntil,
            'note' => $data['note'] ?? null,
        ]);

        return $this->success(new WorkerQualificationResource($workerQualification->load(['qualification', 'grantedBy', 'verifiedBy'])), 'Qualification updated');
    }

    /**
     * The end date to store: required for a qualification that expires, always
     * empty for one that doesn't (a degree has no "valid until"). Returns false
     * when a required date is missing.
     */
    private function validUntilFor(Qualification $qualification, ?string $given): string|false|null
    {
        if (! $qualification->requires_expiry) {
            return null;
        }

        return $given ? Carbon::parse($given)->toDateString() : false;
    }

    public function destroy(User $user, WorkerQualification $workerQualification)
    {
        abort_unless($workerQualification->worker_id === $user->id, 404);

        $workerQualification->delete();

        return $this->success(null, 'Qualification revoked');
    }
}

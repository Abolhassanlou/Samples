<?php

namespace Modules\Employee\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Controllers\Controller;
use Modules\Core\Traits\ApiResponse;
use Modules\Employee\Http\Resources\WorkerDirectoryResource;
use Modules\Employee\Models\CustomFieldAnswer;
use Modules\Employee\Models\Worker;
use Modules\Employee\Models\WorkerDocument;
use Modules\Employee\Models\WorkerQualification;
use Modules\Organization\Services\BranchAccessService;

/**
 * A dispatcher-facing search/filter directory — deliberately distinct
 * from Authentication's Users listing (an access-control concern gated
 * by users.manage, usually admin-only). This is about finding the right
 * worker to staff a shift: by qualification, home branch, contract
 * terms, and availability at a specific day/time. Gated by
 * shifts.dispatch, so both Company Admin and Dispatcher can use it —
 * see routes/api.php.
 */
class WorkerDirectoryController extends Controller
{
    use ApiResponse;

    public function index(Request $request)
    {
        $query = Worker::query()
            ->with([
                'user',
                'companyWorker.homeBranch',
                'companyWorker.contracts',
                'validQualifications.qualification',
                // Weekly template rows, plus dated rows for the next two
                // weeks only — a worker who's saved months of dated
                // availability would otherwise ship every one of those
                // rows on every directory request, for a card that only
                // has room for the near term anyway.
                'availability' => fn ($a) => $a
                    ->where(fn ($w) => $w->whereNull('date')
                        ->orWhereBetween('date', [now()->toDateString(), now()->addDays(13)->toDateString()]))
                    ->orderBy('date')->orderBy('day_of_week')->orderBy('start_time'),
            ]);

        // Someone restricted to some branches only sees the workers whose home branch is one of them.
        $allowedBranches = BranchAccessService::make()->allowedFor($request->user());
        if ($allowedBranches !== null) {
            $query->whereHas('companyWorker', fn ($q) => $q->whereIn('home_branch_id', $allowedBranches));
        }

        if ($request->filled('branch_id')) {
            $query->whereHas('companyWorker', function ($q) use ($request) {
                $q->where('home_branch_id', $request->integer('branch_id'));
            });
        }

        if ($request->boolean('night_shift')) {
            $query->whereHas('companyWorker', function ($q) {
                $q->where('works_night_shifts', true);
            });
        }

        // Filter by work_authorization_status directly — e.g. ?work_
        // authorization_status=expired surfaces exactly the workers
        // ExpireWorkAuthorizations just flipped, right alongside every
        // other search/filter this directory already supports (branch,
        // qualification, availability, ...), rather than only being
        // visible on the separate expiring-documents dashboard list.
        if ($request->filled('work_authorization_status')) {
            $query->where('work_authorization_status', $request->query('work_authorization_status'));
        }

        // NOTE: $request->string() returns a Stringable OBJECT, not a
        // plain string — using it as an Eloquent where() value can fail
        // to bind/match correctly. $request->query() returns the raw
        // string instead (same fix as WorkerDocumentController::types(),
        // CustomFieldDefinitionController, and CustomDocumentTypeController).
        if ($request->filled('contract_type') || $request->filled('work_time_model')) {
            $query->whereHas('companyWorker.contracts', function ($q) use ($request) {
                $q->where('status', 'active');
                if ($request->filled('contract_type')) {
                    $q->where('contract_type', $request->query('contract_type'));
                }
                if ($request->filled('work_time_model')) {
                    $q->where('work_time_model', $request->query('work_time_model'));
                }
            });
        }

        // Only workers who are actually assignable right now: active
        // employment relationship, an active (non-expired) contract,
        // valid (or not-required) work authorization, AND — if a
        // work_authorization_expiry_date is on file — that it hasn't
        // already passed. Mirrors WorkerEligibility::isAssignable()
        // exactly (see that class's docblock for why the expiry check
        // is independent of the status check).
        if ($request->boolean('eligible')) {
            $query->where('status', 'active')
                ->whereIn('work_authorization_status', ['valid', 'not_required'])
                ->where(function ($w) {
                    $w->whereNull('work_authorization_expiry_date')
                        ->orWhereDate('work_authorization_expiry_date', '>=', now()->toDateString());
                })
                ->whereHas('companyWorker', function ($q) {
                    $q->where('status', 'active')
                        ->whereHas('contracts', function ($c) {
                            $c->where('status', 'active')
                                ->where(function ($d) {
                                    $d->whereNull('end_date')->orWhereDate('end_date', '>=', now()->toDateString());
                                });
                        });
                });
        }

        if ($request->filled('qualification_id')) {
            // Only a qualification that is still valid counts for the filter.
            $query->whereHas('validQualifications', function ($q) use ($request) {
                $q->where('qualification_id', $request->integer('qualification_id'));
            });
        }

        // The review queue: workers who changed a confirmed document and are
        // still waiting for an admin to decide (see WorkerController::update).
        if ($request->boolean('work_authorization_changed')) {
            $query->whereNotNull('work_authorization_change');
        }

        // Preferred: date (YYYY-MM-DD) + time (HH:MM), given together — a
        // worker matches if they're available at that time ON THAT DATE,
        // either through a dated row for exactly that date or a weekly
        // template row for that date's weekday.
        if ($request->filled('date') && $request->filled('time')) {
            $request->validate(['date' => ['date_format:Y-m-d']]);
            $date = Carbon::createFromFormat('Y-m-d', $request->query('date'));

            $query->whereHas('availability', function ($q) use ($request, $date) {
                $q->where(function ($w) use ($date) {
                    $w->whereDate('date', $date->toDateString())
                        ->orWhere(fn ($weekly) => $weekly->whereNull('date')->where('day_of_week', $date->dayOfWeek));
                })
                    ->where('start_time', '<=', $request->query('time'))
                    ->where('end_time', '>=', $request->query('time'));
            });
        }

        // Older form, kept so existing callers still work: day_of_week
        // (0=Sunday..6=Saturday) + time. With dated rows that has to mean
        // "a weekly template row, or a dated row on some upcoming date
        // with that weekday" — without the date check below, a worker's
        // availability on last month's Tuesdays would still match.
        // Prefer date + time above; that one answers a specific day.
        if ($request->filled('day_of_week') && $request->filled('time')) {
            $query->whereHas('availability', function ($q) use ($request) {
                $q->where('day_of_week', $request->integer('day_of_week'))
                    ->where(fn ($w) => $w->whereNull('date')->orWhereDate('date', '>=', now()->toDateString()))
                    ->where('start_time', '<=', $request->query('time'))
                    ->where('end_time', '>=', $request->query('time'));
            });
        }

        if ($request->filled('search')) {
            // Safe as-is, unlike the where() calls above — string
            // interpolation ("%{$search}%") calls Stringable's own
            // __toString() automatically, so this never hits the same
            // binding issue.
            $search = $request->string('search');
            // One group, so the search can never loosen the filters above (branch, status, …).
            $query->where(function ($group) use ($search) {
                $group->whereHas('user', function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('personnel_number', 'like', "%{$search}%");
                })->orWhereHas('companyWorker', function ($q) use ($search) {
                    $q->where('employee_number', 'like', "%{$search}%");
                });
            });
        }

        $workers = $query->get();

        // The other branches of each worker (besides the home branch), for the Branch column.
        $extras = DB::table('user_branch')
            ->join('branches', 'branches.id', '=', 'user_branch.branch_id')
            ->whereIn('user_branch.user_id', $workers->pluck('user_id'))
            ->orderBy('branches.name')
            ->get(['user_branch.user_id', 'branches.id as branch_id', 'branches.name'])
            ->groupBy('user_id');

        $workers->each(function ($worker) use ($extras) {
            $home = $worker->companyWorker?->home_branch_id;
            $worker->setAttribute('extra_branch_names', ($extras[$worker->user_id] ?? collect())
                ->filter(fn ($branch) => $branch->branch_id != $home)
                ->pluck('name')->values()->all());
        });

        return $this->success(WorkerDirectoryResource::collection($workers));
    }

    /**
     * Powers the admin dashboard's "needs attention" list — everything of a worker that is already
     * past its last valid day, or ends within the next 30 days, most urgent first:
     *   - the work authorization (passport / ID / visa),
     *   - the certificates the worker uploaded (a certificate renewed by a newer upload with the same
     *     name is not listed any more),
     *   - qualifications with a "valid until" (licences, first aid …),
     *   - the questions with a "valid until" (driving licence, skills with an expiry).
     * A plain list the admin sees on every login — nothing is sent (a pull, not a push). 30 days is a
     * fixed threshold for now, not a per-company setting.
     */
    public function expiringDocuments(Request $request)
    {
        $limit = Carbon::now()->addDays(30)->startOfDay();
        $rows = collect();

        // 1. Work authorization
        Worker::with('user')
            ->whereNotNull('work_authorization_expiry_date')
            ->whereDate('work_authorization_expiry_date', '<=', $limit->toDateString())
            ->get()
            ->each(function ($w) use ($rows) {
                if (! $w->user) {
                    return;
                }
                $rows->push($this->expiryRow($w->user, 'work_authorization', 'Work authorization', $w->work_authorization_type ?: 'Work authorization', $w->work_authorization_expiry_date) + [
                    'work_authorization_status' => $w->work_authorization_status,
                    'work_authorization_type' => $w->work_authorization_type,
                    'work_authorization_expiry_date' => $w->work_authorization_expiry_date,
                ]);
            });

        // 2. Certificates: per worker and name only the one that lasts longest (a renewal replaces the old one).
        WorkerDocument::with('worker')
            ->where('document_type', 'certificate')
            ->whereNotNull('expires_at')
            ->where('review_status', '!=', 'rejected')
            ->get()
            ->groupBy(fn ($d) => $d->worker_id.'|'.mb_strtolower(trim((string) $d->title)))
            ->map(fn ($group) => $group->sortByDesc('expires_at')->first())
            ->filter(fn ($d) => $d->worker && $d->expires_at->lte($limit))
            ->each(fn ($d) => $rows->push($this->expiryRow($d->worker, 'certificate', 'Certificate', $d->title ?: 'Certificate', $d->expires_at)));

        // 3. Qualifications with an end date. Skills are covered by their question (4).
        WorkerQualification::with(['worker', 'qualification'])
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '<=', $limit->toDateString())
            ->whereHas('qualification', fn ($q) => $q->whereNull('custom_field_definition_id'))
            ->get()
            ->each(function ($q) use ($rows) {
                if ($q->worker && $q->qualification) {
                    $rows->push($this->expiryRow($q->worker, 'qualification', 'Qualification', $q->qualification->name, $q->valid_until));
                }
            });

        // 4. Answers with an end date, only where the question was really answered.
        CustomFieldAnswer::with(['worker', 'fieldDefinition'])
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '<=', $limit->toDateString())
            ->whereHas('fieldDefinition', fn ($q) => $q->where('is_active', true)->where('has_expiry', true))
            ->get()
            ->filter(fn ($a) => $a->worker && ! in_array(trim((string) $a->value), ['', '[]', 'false', '0', 'null'], true))
            ->each(fn ($a) => $rows->push($this->expiryRow($a->worker, 'answer', 'Question', $a->fieldDefinition->label, $a->valid_until)));

        // Restricted to some branches: only the workers of those branches.
        $allowedBranches = BranchAccessService::make()->allowedFor($request->user());
        if ($allowedBranches !== null) {
            $userIds = Worker::whereHas('companyWorker', fn ($q) => $q->whereIn('home_branch_id', $allowedBranches))->pluck('user_id')->all();
            $rows = $rows->filter(fn ($row) => in_array($row['user_id'], $userIds, true));
        }

        return $this->success($rows->sortBy('expiry_date')->values()->take(300));
    }

    /** One line of the list: who, what kind of document, which one, and its last valid day. */
    private function expiryRow($user, string $kind, string $kindLabel, string $label, $date): array
    {
        $day = Carbon::parse($date)->startOfDay();

        return [
            'key' => $kind.'-'.$user->id.'-'.md5($label),
            'user_id' => $user->id,
            'personnel_number' => $user->personnel_number,
            'name' => $user->name,
            'kind' => $kind,
            'kind_label' => $kindLabel,
            'label' => $label,
            'expiry_date' => $day->toDateString(),
            // Expired once the last valid day is over — the same rule as WorkerEligibility.
            'is_expired' => $day->lt(today()),
        ];
    }
}

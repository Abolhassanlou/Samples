<?php

namespace Modules\Employee\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Traits\ApiResponse;
use Modules\Employee\Http\Requests\QualificationRequest;
use Modules\Employee\Http\Resources\QualificationResource;
use Modules\Employee\Models\CustomFieldDefinition;
use Modules\Employee\Models\Qualification;
use Modules\Employee\Models\WorkerQualification;

/**
 * Authorization for mutating actions handled at the route level
 * (permission:qualifications.manage). Viewing the catalog only requires
 * being an authenticated company user.
 */
class QualificationController extends Controller
{
    use ApiResponse;

    /**
     * Someone who manages people or shifts sees the whole catalog. A worker only
     * gets the ones they fill in themselves — the company's internal
     * qualifications are never even named to them.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $staff = $user->can('qualifications.manage') || $user->can('users.manage') || $user->can('shifts.dispatch');

        $query = Qualification::orderBy('name');

        // What an event (or a filter) can ask for is exactly the skills defined in Worker settings
        // (Questions → Skills) that are switched on — each has its linked qualification (see
        // SkillQualificationSync). Old stand-alone catalog entries are not offered any more; shifts that
        // already require one keep it. (Before the link migration exists there is nothing to filter by.)
        if (Schema::hasColumn('qualifications', 'custom_field_definition_id')) {
            $skills = Qualification::whereIn(
                'custom_field_definition_id',
                CustomFieldDefinition::where('category', 'skill')->where('is_active', true)->pluck('id')
            )->pluck('id');

            // The skills themselves and their sub-branches (Mathematic → Mathematic: Algebra).
            $query->where(fn ($q) => $q->whereIn('id', $skills)->when(
                Schema::hasColumn('qualifications', 'parent_qualification_id'),
                fn ($q) => $q->orWhereIn('parent_qualification_id', $skills)
            ));
        }

        if (! $staff) {
            $query->where('filled_by', 'worker');
        }

        return $this->success(QualificationResource::collection($query->get()));
    }

    public function store(QualificationRequest $request)
    {
        $qualification = Qualification::create($this->normalized($request->validated()));

        return $this->success(new QualificationResource($qualification), 'Qualification created', 201);
    }

    public function update(QualificationRequest $request, Qualification $qualification)
    {
        $qualification->update($this->normalized($request->validated()));

        // Claims already waiting for an admin follow the skill's new setting:
        // switch "needs verification" off and they count; on again and they wait.
        if ($qualification->wasChanged('requires_verification')) {
            WorkerQualification::where('qualification_id', $qualification->id)
                ->where('source', 'self_declared')
                ->whereNull('verified_by')
                ->update(['is_verified' => ! $qualification->requires_verification]);
        }

        return $this->success(new QualificationResource($qualification), 'Qualification updated');
    }

    /** A skill the worker fills in is, by definition, visible to them. */
    private function normalized(array $data): array
    {
        if (($data['filled_by'] ?? null) === 'worker') {
            $data['visible_to_worker'] = true;
        }

        return $data;
    }

    public function destroy(Qualification $qualification)
    {
        $qualification->delete();

        return $this->success(null, 'Qualification deleted');
    }
}

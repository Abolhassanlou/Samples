<?php

namespace Modules\Organization\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Authentication\Models\User;
use Modules\Core\Traits\ApiResponse;
use Modules\Organization\Models\Branch;

/**
 * Manages which branches a dispatcher is restricted to (see
 * BranchAccessService for the underlying rule: zero rows = unrestricted).
 *
 * Authorization is handled entirely at the route level — nested under the
 * same `permission:branches.manage` group as the rest of branch management
 * (see routes/api.php).
 */
class UserBranchController extends Controller
{
    use ApiResponse;

    /**
     * Everybody at once, for the Users page:
     *   restrictions: { "<user id>": [branch ids] } — for staff the only branches they may work in (no entry = every
     *                 branch), for a worker the branches they see besides their home branch;
     *   homes:        { "<user id>": home branch id | null } — only for users who are workers.
     */
    public function all()
    {
        $restrictions = DB::table('user_branch')->orderBy('branch_id')->get()->groupBy('user_id')->map(fn ($rows) => $rows->pluck('branch_id')->values());

        $homes = DB::table('company_workers')
            ->join('workers', 'workers.id', '=', 'company_workers.worker_id')
            ->get(['workers.user_id', 'company_workers.home_branch_id'])
            ->mapWithKeys(fn ($row) => [$row->user_id => $row->home_branch_id]);

        return $this->success([
            'restrictions' => $restrictions->isEmpty() ? (object) [] : $restrictions,
            'homes' => $homes->isEmpty() ? (object) [] : $homes,
        ]);
    }

    /** Replaces the list: { branch_ids: [1, 3] }. An empty list means no restriction: every branch. */
    public function replace(Request $request, User $user)
    {
        $data = $request->validate([
            'branch_ids' => ['present', 'array'],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
        ]);

        $ids = collect($data['branch_ids'])->unique()->values();

        DB::transaction(function () use ($user, $ids) {
            DB::table('user_branch')->where('user_id', $user->id)->whereNotIn('branch_id', $ids)->delete();

            foreach ($ids as $branchId) {
                DB::table('user_branch')->insertOrIgnore([
                    'user_id' => $user->id,
                    'branch_id' => $branchId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return $this->success([
            'user_id' => $user->id,
            'restricted' => $ids->isNotEmpty(),
            'branch_ids' => $ids,
        ], 'Branches saved');
    }

    public function index(User $user)
    {
        $branchIds = DB::table('user_branch')->where('user_id', $user->id)->pluck('branch_id');

        return $this->success([
            'user_id' => $user->id,
            'restricted' => $branchIds->isNotEmpty(),
            'branch_ids' => $branchIds,
        ]);
    }

    public function store(Request $request, User $user)
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
        ]);

        DB::table('user_branch')->insertOrIgnore([
            'user_id' => $user->id,
            'branch_id' => $data['branch_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->success(null, 'Branch restriction added', 201);
    }

    public function destroy(User $user, Branch $branch)
    {
        DB::table('user_branch')->where('user_id', $user->id)->where('branch_id', $branch->id)->delete();

        return $this->success(null, 'Branch restriction removed');
    }
}

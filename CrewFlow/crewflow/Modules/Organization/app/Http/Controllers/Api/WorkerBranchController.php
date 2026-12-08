<?php

namespace Modules\Organization\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Authentication\Models\User;
use Modules\Core\Traits\ApiResponse;

/**
 * The other branches a worker may see shifts of, besides their home branch (set on the employment
 * relationship). Kept in user_branch, the same list the Users page edits. With them the worker sees and can show interest in those branches' shifts, and the
 * branch's phone and address next to the shift. Route-level permission: users.manage.
 */
class WorkerBranchController extends Controller
{
    use ApiResponse;

    public function index(User $user)
    {
        return $this->success(['branch_ids' => $this->ids($user)]);
    }

    /** Replaces the whole list: { branch_ids: [1, 3] } (an empty list removes them all). */
    public function update(Request $request, User $user)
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

        return $this->success(['branch_ids' => $this->ids($user)], 'Branches saved');
    }

    private function ids(User $user): array
    {
        return DB::table('user_branch')->where('user_id', $user->id)->orderBy('branch_id')->pluck('branch_id')->all();
    }
}

<?php

namespace Modules\Organization\Services;

use Illuminate\Support\Facades\DB;
use Modules\Authentication\Models\User;

/**
 * Encapsulates the "is this dispatcher restricted to specific branches"
 * rule. Deliberately implemented here (Organization), not as a relation on
 * Core's User model, since Core must not depend on Organization (Branch).
 *
 * Rule: a user with zero rows in `user_branch` has unrestricted access to
 * every branch. A user with one or more rows is restricted to exactly
 * those branches.
 */
class BranchAccessService
{
    public static function make(): self
    {
        return app(self::class);
    }

    /** Null = every branch (admins, and anyone without a restriction); otherwise the branches they may work in. */
    public function allowedFor(?User $user): ?array
    {
        // The Company Admin always sees every branch, whatever is set for them. The same for anyone who does
        // not dispatch (a worker): for them user_branch only adds branches to the home branch, it limits nothing.
        if (! $user || $user->hasRole('Company Admin') || ! $user->can('shifts.dispatch')) {
            return null;
        }

        return $this->allowedBranchIds($user);
    }

    /** May this user work with something of this branch? A restricted user never gets a thing without a branch. */
    public function canAccess(?User $user, $branchId): bool
    {
        $allowed = $this->allowedFor($user);

        return $allowed === null || ($branchId !== null && in_array((int) $branchId, $allowed, true));
    }

    public function isRestricted(User $user): bool
    {
        return DB::table('user_branch')->where('user_id', $user->id)->exists();
    }

    /**
     * @return array<int>|null Null means unrestricted (every branch allowed).
     */
    public function allowedBranchIds(User $user): ?array
    {
        $ids = DB::table('user_branch')
            ->where('user_id', $user->id)
            ->pluck('branch_id')
            ->all();

        return $ids === [] ? null : $ids;
    }
}

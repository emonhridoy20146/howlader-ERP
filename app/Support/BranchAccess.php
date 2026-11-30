<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see which branch's documents.
 *
 * Admins, accountants and roles holding `location.view-all` see every branch.
 * Everyone else sees only the branches assigned to them; a user with no
 * assigned branch sees no branch documents at all.
 */
class BranchAccess
{
    public static function seesAllBranches(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isAdmin()
            || $user->hasPermission('location.view-all')
            || in_array('accountant', $user->roleSlugs(), true);
    }

    /**
     * Branch ids the user may open, or null when every branch is allowed.
     *
     * @return list<int>|null
     */
    public static function allowedIds(?User $user): ?array
    {
        if (self::seesAllBranches($user)) {
            return null;
        }

        if (! $user) {
            return [];
        }

        return array_values(array_map('intval', $user->accessibleLocationIds()));
    }

    public static function canAccess(?User $user, ?int $branchId): bool
    {
        $allowed = self::allowedIds($user);
        if ($allowed === null) {
            return true;
        }

        return $branchId !== null && in_array((int) $branchId, $allowed, true);
    }

    /**
     * Restrict a query to the user's branches (no-op for all-branch users).
     */
    public static function scope(Builder $query, ?User $user, string $column = 'branch_id'): Builder
    {
        $allowed = self::allowedIds($user);
        if ($allowed === null) {
            return $query;
        }

        return $allowed === []
            ? $query->whereRaw('1 = 0')
            : $query->whereIn($column, $allowed);
    }
}

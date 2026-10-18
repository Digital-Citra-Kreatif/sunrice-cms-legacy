<?php

declare(strict_types=1);

namespace Sunrice\Permissions;

use Spatie\Permission\Models\Role;
use Sunrice\Policies\UserPolicy;

/**
 * Who may manage whom. Roles have no levels: a user or role is "strictly
 * below" someone when every permission it has, they have too, and they
 * have at least one more. Side-by-side roles (an Editor and a Shop
 * Manager, each with permissions the other lacks) are below neither.
 * Super admins are above everyone.
 */
class PermissionRank
{
    /**
     * Every permission a user has, through roles or directly.
     *
     * @return array<int, string>
     */
    public static function of(mixed $user): array
    {
        if (! is_object($user) || ! method_exists($user, 'getAllPermissions')) {
            return [];
        }

        return array_values(array_unique($user->getAllPermissions()->pluck('name')->all()));
    }

    /** @return array<int, string> */
    public static function ofRole(Role $role): array
    {
        return $role->permissions->pluck('name')->all();
    }

    /** @param  array<int, string>  $permissions */
    public static function strictlyBelow(array $permissions, mixed $actor): bool
    {
        if (UserPolicy::isSuperAdmin($actor)) {
            return true;
        }
        $mine = static::of($actor);

        return array_diff($permissions, $mine) === [] && array_diff($mine, $permissions) !== [];
    }

    /**
     * Permissions in $permissions that $actor doesn't have.
     *
     * @param  array<int, string>  $permissions
     * @return array<int, string>
     */
    public static function missing(array $permissions, mixed $actor): array
    {
        return UserPolicy::isSuperAdmin($actor) ? [] : array_values(array_diff($permissions, static::of($actor)));
    }

    /** Whether $actor may manage $user (edit, delete, change roles). */
    public static function userBelow(mixed $user, mixed $actor): bool
    {
        return ! UserPolicy::isSuperAdmin($user) && static::strictlyBelow(static::of($user), $actor);
    }

    /** Whether $actor may give, take away, edit or delete $role. */
    public static function roleBelow(Role $role, mixed $actor): bool
    {
        return $role->name !== config('sunrice.super_admin_role') && static::strictlyBelow(static::ofRole($role), $actor);
    }
}

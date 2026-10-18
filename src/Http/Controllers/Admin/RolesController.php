<?php

declare(strict_types=1);

namespace Sunrice\Http\Controllers\Admin;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Sunrice\Activity\ActivityLogger;
use Sunrice\Permissions\PermissionRank;
use Sunrice\Permissions\PermissionRegistry;
use Sunrice\Policies\UserPolicy;
use Sunrice\Security\SecurityLog;

class RolesController extends Controller
{
    use AuthorizesRequests;

    public function index(): Response
    {
        $this->authorize('viewAny', Role::class);

        return Inertia::render('Roles/Index', [
            'roles' => Role::query()->withCount('permissions')->orderBy('name')->get()
                ->map(fn (Role $r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'permissions_count' => $r->permissions_count,
                    'deletable' => request()->user()->can('delete', $r),
                ]),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Role::class);

        return Inertia::render('Roles/Edit', [
            'role' => null,
            'permissionGroups' => app(PermissionRegistry::class)->grouped(),
            'grantable' => static::grantable(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Role::class);

        $guard = config('sunrice.auth.guard', 'web');
        $known = app(PermissionRegistry::class)->names();
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('roles', 'name')],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in($known)],
        ], [], ['permissions.*' => 'permission']);

        $this->guardRank($request, $validated['permissions'] ?? []);

        /** @var Role $role */
        $role = Role::create(['name' => $validated['name'], 'guard_name' => $guard]);
        foreach ($validated['permissions'] ?? [] as $name) {
            Permission::findOrCreate($name, $guard);
        }
        $role->syncPermissions($validated['permissions'] ?? []);
        app(ActivityLogger::class)->record('updated', $role, ['changes' => ['permissions']]);
        static::recordPermissionChange($role, [], $validated['permissions'] ?? []);

        return redirect()->route('sunrice.admin.roles.edit', $role)->with('success', "Role \"{$role->name}\" created.");
    }

    public function edit(Role $role): Response
    {
        $this->authorize('view', $role);

        return Inertia::render('Roles/Edit', [
            'role' => [
                'id' => $role->id,
                'name' => $role->name,
                'permissions' => $role->permissions->pluck('name'),
                'editable' => request()->user()->can('update', $role),
            ],
            'permissionGroups' => app(PermissionRegistry::class)->grouped(),
            'grantable' => static::grantable(),
        ]);
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $this->authorize('update', $role);

        $guard = config('sunrice.auth.guard', 'web');
        $known = app(PermissionRegistry::class)->names();
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('roles', 'name')->ignore($role)],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', function (string $attribute, mixed $value, \Closure $fail) use ($known, $guard): void {
                if (! in_array($value, $known, true) && ! Permission::query()->where('guard_name', $guard)->where('name', $value)->exists()) {
                    $fail("Unknown permission \"{$value}\".");
                }
            }],
        ], [], ['permissions.*' => 'permission']);

        // Hidden permissions (deleted collections and taxonomies) are kept
        // as they are; the role must stay strictly below its editor.
        $hidden = array_values(array_diff(
            array_intersect($role->permissions->pluck('name')->all(), $known),
            app(PermissionRegistry::class)->visibleNames(),
        ));
        if (isset($validated['permissions'])) {
            $this->guardRank($request, array_values(array_unique([...$validated['permissions'], ...$hidden])));
        }

        if (isset($validated['name'])) {
            $role->update(['name' => $validated['name']]);
        }
        if (isset($validated['permissions'])) {
            // The editor lists every permission the registry knows about,
            // including ones for collections created since the last sync.
            foreach (array_intersect($validated['permissions'], $known) as $name) {
                Permission::findOrCreate($name, $guard);
            }
            // Keep what the editor doesn't show (deleted collections and
            // taxonomies), so restoring one keeps this role's access.
            $before = $role->permissions->pluck('name')->sort()->values()->all();
            $role->syncPermissions(array_values(array_unique([...$validated['permissions'], ...$hidden])));
            $after = $role->refresh()->permissions->pluck('name')->sort()->values()->all();
            if ($after !== $before) {
                app(ActivityLogger::class)->record('updated', $role, ['changes' => ['permissions']]);
                static::recordPermissionChange($role, $before, $after);
            }
        }

        return back()->with('success', 'Role saved.');
    }

    /**
     * The permissions the current user may put in a role (null: any, for
     * super admins).
     *
     * @return array<int, string>|null
     */
    protected static function grantable(): ?array
    {
        return UserPolicy::isSuperAdmin(request()->user()) ? null : PermissionRank::of(request()->user());
    }

    /**
     * A role may only hold permissions its author has, and fewer than
     * all of them (PermissionRank): nobody makes a role equal to or above
     * their own access. Super admins may make any role.
     *
     * @param  array<int, string>  $permissions
     */
    protected function guardRank(Request $request, array $permissions): void
    {
        $missing = PermissionRank::missing($permissions, $request->user());
        if ($missing !== []) {
            throw ValidationException::withMessages(['permissions' => 'You can only give permissions you have yourself: not '.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ' and '.(count($missing) - 5).' more' : '').'.']);
        }
        if (! PermissionRank::strictlyBelow($permissions, $request->user())) {
            throw ValidationException::withMessages(['permissions' => 'A role must have less access than yours: leave out at least one of your permissions.']);
        }
    }

    public function destroy(Role $role): RedirectResponse
    {
        $this->authorize('delete', $role);
        if ($role->users()->exists()) {
            return back()->with('error', "Role \"{$role->name}\" is still assigned to users. Unassign it first.");
        }

        $role->delete();

        return redirect()->route('sunrice.admin.roles.index')->with('success', 'Role deleted.');
    }

    /**
     * A security event for permissions given to or taken from a role.
     *
     * @param  array<int, string>  $before
     * @param  array<int, string>  $after
     */
    protected static function recordPermissionChange(Role $role, array $before, array $after): void
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if ($added === [] && $removed === []) {
            return;
        }

        app(SecurityLog::class)->record('permissions changed', null, "Role “{$role->name}”", [
            'role' => $role->name,
            'added' => $added,
            'removed' => $removed,
            'note' => implode('; ', array_filter([
                $added === [] ? null : count($added).' added',
                $removed === [] ? null : count($removed).' removed',
            ])),
        ]);
    }
}

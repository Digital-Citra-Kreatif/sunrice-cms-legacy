<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Sunrice\Permissions\PermissionRank;
use Sunrice\Permissions\SyncPermissions;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

/*
 * Roles have no levels: someone manages a user or role only when its
 * permissions are strictly fewer than theirs (PermissionRank).
 */

beforeEach(function () {
    app(SyncPermissions::class)->handle();
    $editor = ['sunrice.access-admin', 'sunrice.menus.view', 'sunrice.menus.edit', 'sunrice.globals.view'];
    $this->roles = [
        'Customer' => Role::findOrCreate('Customer', 'web'),
        'Author' => Role::findOrCreate('Author', 'web')->givePermissionTo(['sunrice.access-admin', 'sunrice.menus.view']),
        'Editor' => Role::findOrCreate('Editor', 'web')->givePermissionTo($editor),
        // Side by side with Editor: settings, but no menus.
        'Shop Manager' => Role::findOrCreate('Shop Manager', 'web')->givePermissionTo(['sunrice.access-admin', 'sunrice.settings.edit']),
        // Editor plus users and roles.
        'Lead' => Role::findOrCreate('Lead', 'web')->givePermissionTo([...$editor, 'sunrice.users.view', 'sunrice.users.create', 'sunrice.users.edit',
            'sunrice.users.delete', 'sunrice.roles.view', 'sunrice.roles.create', 'sunrice.roles.edit', 'sunrice.roles.delete']),
    ];
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function rankedUser(array $roles, string $email): User
{
    $user = User::query()->create(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => bcrypt('password')]);
    $user->assignRole($roles);

    return $user;
}

it('compares permission sets, not levels', function () {
    $lead = rankedUser(['Lead'], 'lead@x.com');
    $editor = rankedUser(['Editor'], 'editor@x.com');

    expect(PermissionRank::roleBelow($this->roles['Editor'], $lead))->toBeTrue()
        ->and(PermissionRank::roleBelow($this->roles['Lead'], $lead))->toBeFalse()          // equal is not below
        ->and(PermissionRank::roleBelow($this->roles['Shop Manager'], $lead))->toBeFalse()  // side by side
        ->and(PermissionRank::roleBelow($this->roles['Shop Manager'], $editor))->toBeFalse()
        ->and(PermissionRank::roleBelow($this->roles['Editor'], $editor))->toBeFalse()
        ->and(PermissionRank::roleBelow($this->roles['Customer'], $editor))->toBeTrue();
});

it('lets a user promote someone below them, but not to their own level or beside it', function () {
    $lead = rankedUser(['Lead'], 'lead@x.com');
    $member = rankedUser(['Author', 'Customer'], 'member@x.com');
    actingAs($lead);

    put("/cms/users/{$member->id}", ['roles' => ['Author', 'Customer', 'Editor']])->assertSessionHasNoErrors();
    expect($member->fresh()->getRoleNames()->sort()->values()->all())->toBe(['Author', 'Customer', 'Editor']);

    put("/cms/users/{$member->id}", ['roles' => ['Editor', 'Lead']])->assertSessionHasErrors('roles');
    put("/cms/users/{$member->id}", ['roles' => ['Editor', 'Shop Manager']])->assertSessionHasErrors('roles');
    expect($member->fresh()->hasRole('Lead'))->toBeFalse()->and($member->fresh()->hasRole('Shop Manager'))->toBeFalse();

    post('/cms/users', ['name' => 'New', 'email' => 'new@x.com', 'password' => 'secret-pw-123', 'password_confirmation' => 'secret-pw-123', 'roles' => ['Lead']])
        ->assertSessionHasErrors('roles');
    expect(User::query()->where('email', 'new@x.com')->exists())->toBeFalse();
});

it('keeps users at or beside your level out of reach', function () {
    $lead = rankedUser(['Lead'], 'lead@x.com');
    $peer = rankedUser(['Lead'], 'peer@x.com');
    $manager = rankedUser(['Shop Manager'], 'manager@x.com');
    $both = rankedUser(['Author', 'Shop Manager'], 'both@x.com');
    actingAs($lead);

    foreach ([$peer, $manager, $both] as $other) {
        get("/cms/users/{$other->id}/edit")->assertForbidden();
        put("/cms/users/{$other->id}", ['password' => 'taken-over-123', 'password_confirmation' => 'taken-over-123'])->assertForbidden();
        delete("/cms/users/{$other->id}")->assertForbidden();
    }

    get('/cms/users')->assertInertia(fn (AssertableInertia $page) => $page->where('rows.data', fn ($rows) => collect($rows)
        ->filter(fn ($r) => $r['can']['update'])->pluck('email')->sort()->values()->all() === ['lead@x.com']));
});

it('lets you edit your own account but not your own roles', function () {
    $lead = rankedUser(['Lead'], 'lead@x.com');
    actingAs($lead);

    put("/cms/users/{$lead->id}", ['name' => 'Renamed'])->assertSessionHasNoErrors();
    expect($lead->fresh()->name)->toBe('Renamed');

    put("/cms/users/{$lead->id}", ['roles' => ['Lead', 'Editor']])->assertSessionHasErrors('roles');
    put("/cms/users/{$lead->id}", ['roles' => ['Editor']])->assertSessionHasErrors('roles');
    expect($lead->fresh()->getRoleNames()->all())->toBe(['Lead']);

    get("/cms/users/{$lead->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('user.is_self', true)
        ->where('roles', fn ($roles) => collect($roles)->where('assignable', true)->pluck('name')->sort()->values()->all() === ['Author', 'Customer', 'Editor']));
});

it('only lets roles be made or changed below your own access', function () {
    $lead = rankedUser(['Lead'], 'lead@x.com');
    actingAs($lead);

    post('/cms/roles', ['name' => 'Helper', 'permissions' => ['sunrice.access-admin', 'sunrice.menus.view']])->assertSessionHasNoErrors();
    post('/cms/roles', ['name' => 'Sneaky', 'permissions' => ['sunrice.access-admin', 'sunrice.settings.edit']])->assertSessionHasErrors('permissions');
    post('/cms/roles', ['name' => 'Twin', 'permissions' => $this->roles['Lead']->permissions->pluck('name')->all()])->assertSessionHasErrors('permissions');
    expect(Role::query()->whereIn('name', ['Sneaky', 'Twin'])->exists())->toBeFalse();

    // Your own role, and one beside it, are out of reach.
    put("/cms/roles/{$this->roles['Lead']->id}", ['name' => 'Lead', 'permissions' => ['sunrice.access-admin']])->assertForbidden();
    put("/cms/roles/{$this->roles['Shop Manager']->id}", ['name' => 'Shop Manager'])->assertForbidden();
    delete("/cms/roles/{$this->roles['Shop Manager']->id}")->assertForbidden();

    // A role below you can't be raised to (or past) your level.
    put("/cms/roles/{$this->roles['Editor']->id}", ['permissions' => [...$this->roles['Editor']->permissions->pluck('name'), 'sunrice.settings.edit']])
        ->assertSessionHasErrors('permissions');
    expect($this->roles['Editor']->fresh()->hasPermissionTo('sunrice.settings.edit'))->toBeFalse();

    get("/cms/roles/{$this->roles['Editor']->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('role.editable', true)
        ->where('grantable', fn ($grantable) => collect($grantable)->contains('sunrice.users.edit') && ! collect($grantable)->contains('sunrice.settings.edit')));
});

it('leaves super admins free to manage anyone', function () {
    $super = actingAsSuperAdmin();
    $lead = rankedUser(['Lead'], 'lead@x.com');

    put("/cms/users/{$lead->id}", ['roles' => ['Lead', 'Shop Manager']])->assertSessionHasNoErrors();
    put("/cms/roles/{$this->roles['Lead']->id}", ['name' => 'Lead', 'permissions' => ['sunrice.access-admin', 'sunrice.settings.edit']])->assertSessionHasNoErrors();
    get("/cms/roles/{$this->roles['Lead']->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page->where('grantable', null));
    expect($super)->not->toBeNull();
});

it('checks who you can manage on the users list without a query per user', function () {
    actingAs(rankedUser(['Lead'], 'lead@x.com'));
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        get('/cms/users')->assertOk();

        return count(DB::getQueryLog());
    };

    rankedUser(['Author'], 'a1@x.com');
    $queries(); // warms the permission cache
    $few = $queries();
    foreach (range(2, 8) as $i) {
        rankedUser(['Author', 'Customer'], "a{$i}@x.com");
    }

    expect($queries())->toBe($few);
});

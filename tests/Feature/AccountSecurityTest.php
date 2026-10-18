<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Sunrice\Models\ActivityLog;
use Sunrice\Models\ApiToken;
use Sunrice\Models\Setting;
use Sunrice\Permissions\SyncPermissions;
use Sunrice\Security\AccountGuard;
use Sunrice\Security\SecurityLog;
use Sunrice\Support\SiteSettings;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

/** The account's security actions, oldest first. */
function accountActions(User $user): array
{
    return ActivityLog::query()->where('source', SecurityLog::SOURCE)->where('subject_id', (string) $user->id)
        ->where('action', '!=', 'alert sent')->orderBy('id')->pluck('action')->all();
}

function accountMcp(string $token): TestResponse
{
    return postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => "Bearer {$token}"]);
}

beforeEach(function () {
    Setting::set('site', []);
    Cache::forget(SiteSettings::CACHE_KEY);
    Mail::fake();
    app(SyncPermissions::class)->handle();
    $this->user = User::query()->create(['name' => 'Rina', 'email' => 'rina@example.com', 'password' => Hash::make('secret-pw')]);
    $role = Role::findOrCreate('member', 'web');
    $role->givePermissionTo(['sunrice.access-admin', 'sunrice.ai-access']);
    $this->user->assignRole($role);
    RateLimiter::clear('sunrice-login-account|rina@example.com');
});

it('locks an account: no login, no admin pages, no AI tokens, until unlocked', function () {
    [, $plain] = ApiToken::issue($this->user->id, 'Claude');
    $admin = actingAsSuperAdmin();

    post("/cms/users/{$this->user->id}/lock", ['reason' => 'Password may have leaked'])->assertSessionHas('success');

    // Its open session ends on the next page.
    actingAs($this->user);
    get('/cms')->assertRedirect(route('sunrice.admin.login'))->assertSessionHas('error', 'This account is locked. Ask an administrator to unlock it.');
    expect(Auth::check())->toBeFalse();

    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertSessionHasErrors(['email' => 'This account is locked. Ask an administrator to unlock it.']);
    expect(Auth::check())->toBeFalse();
    accountMcp($plain)->assertForbidden();

    actingAs($admin);
    get('/cms/users')->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)->firstWhere('email', 'rina@example.com')['locked'] === true));
    get("/cms/users/{$this->user->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('security.locked.by', 'Admin')
        ->where('security.locked.reason', 'Password may have leaked')
        ->where('security.events.0.action', 'Login blocked'));

    delete("/cms/users/{$this->user->id}/lock")->assertSessionHas('success', 'Rina can log in again.');
    Auth::logout();
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertRedirect(route('sunrice.admin.dashboard'));
    accountMcp($plain)->assertOk();

    expect(accountActions($this->user))->toBe(['account locked by admin', 'login blocked', 'account unlocked', 'logged in']);
    $line = ActivityLog::query()->where('action', 'account locked by admin')->firstOrFail();
    expect($line->user_name)->toBe('Admin')
        ->and($line->properties['note'])->toBe('Password may have leaked');
});

it('signs an account out everywhere, with any session driver', function () {
    $tokenBefore = $this->user->getRememberToken();
    actingAsSuperAdmin();
    post("/cms/users/{$this->user->id}/sign-out")->assertSessionHas('success', 'Rina was signed out everywhere.');

    expect($this->user->fresh()->getRememberToken())->not->toBe($tokenBefore);

    // A session from before is signed out; one from after stays.
    actingAs($this->user)->withSession([AccountGuard::LOGIN_AT => now()->subHour()->getTimestamp()]);
    get('/cms')->assertRedirect(route('sunrice.admin.login'))->assertSessionHas('error', 'You were signed out. Please log in again.');
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertRedirect();
    get('/cms')->assertOk();

    expect(accountActions($this->user))->toBe(['signed out everywhere', 'logged in']);
});

it('deletes the other sessions right away with the database session driver, and keeps your own', function () {
    foreach ([['a', $this->user->id], ['b', $this->user->id], ['c', 999]] as [$id, $user]) {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user, 'payload' => '', 'last_activity' => time()]);
    }
    config(['session.driver' => 'database']);

    actingAs($this->user)->withSession([AccountGuard::LOGIN_AT => now()->subHour()->getTimestamp()]);
    $this->user->givePermissionTo('sunrice.users.edit');
    post("/cms/users/{$this->user->id}/sign-out")->assertSessionHas('success', 'You were signed out on your other devices.');

    expect(DB::table('sessions')->whereIn('id', ['a', 'b'])->count())->toBe(0)
        ->and(DB::table('sessions')->where('id', 'c')->exists())->toBeTrue()
        ->and(ActivityLog::query()->where('action', 'signed out everywhere')->value('properties')['note'])->toBe('2 sessions ended');
    // Still signed in here.
    get('/cms')->assertOk();
});

it('revokes an account\'s AI tokens', function () {
    [, $plain] = ApiToken::issue($this->user->id, 'Claude');
    ApiToken::issue($this->user->id, 'Cursor');
    actingAsSuperAdmin();

    post("/cms/users/{$this->user->id}/revoke-tokens")->assertSessionHas('success', '2 AI access tokens revoked.');

    expect(ApiToken::query()->where('user_id', $this->user->id)->count())->toBe(0)
        ->and(ActivityLog::query()->where('action', 'tokens revoked')->value('properties')['note'])->toBe('2 AI access tokens');
    accountMcp($plain)->assertUnauthorized();
});

it('needs the right to edit the user, and never locks yourself', function () {
    $manager = User::query()->create(['name' => 'Manager', 'email' => 'manager@example.com', 'password' => Hash::make('x')]);
    $manager->assignRole(Role::findOrCreate('manager', 'web')->givePermissionTo(['sunrice.access-admin', 'sunrice.users.view', 'sunrice.users.edit', 'sunrice.ai-access']));
    $boss = User::query()->create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('x')]);
    $boss->assignRole(Role::findOrCreate(config('sunrice.super_admin_role'), 'web'));

    actingAs($this->user);
    post("/cms/users/{$boss->id}/lock")->assertForbidden();
    actingAs($manager);
    post("/cms/users/{$boss->id}/lock")->assertForbidden();
    post("/cms/users/{$boss->id}/sign-out")->assertForbidden();
    post("/cms/users/{$manager->id}/lock")->assertSessionHas('error', 'You cannot lock your own account.');
    post("/cms/users/{$this->user->id}/lock")->assertSessionHas('success');

    expect(app(AccountGuard::class)->isLocked($this->user))->toBeTrue()
        ->and(app(AccountGuard::class)->isLocked($manager))->toBeFalse();
});

it('shows and lifts a lock after too many wrong passwords', function () {
    config(['sunrice.auth.throttle' => ['attempts' => 50, 'per_ip' => 50, 'per_account' => 2, 'account_lock_seconds' => 900]]);
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);

    actingAsSuperAdmin();
    get("/cms/users/{$this->user->id}/edit")->assertInertia(fn (Assert $page) => $page
        ->where('security.password_lock_minutes', 15)
        ->where('security.locked', null)
        ->where('security.events.0.action', 'Account locked')
        ->where('security.events.0.ip', '127.0.0.1'));

    delete("/cms/users/{$this->user->id}/lock");
    Auth::logout();
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertRedirect(route('sunrice.admin.dashboard'));
});

it('unlocks from the console', function () {
    actingAsSuperAdmin();
    post("/cms/users/{$this->user->id}/lock");
    Auth::logout();

    artisan('sunrice:unlock', ['email' => 'nobody@example.com'])->assertFailed();
    artisan('sunrice:unlock', ['email' => 'rina@example.com'])->assertSuccessful();

    expect(app(AccountGuard::class)->isLocked($this->user))->toBeFalse();
});

it('lets AI agents read security events with get_activity', function () {
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('x')]);
    $admin->assignRole(Role::findOrCreate(config('sunrice.super_admin_role'), 'web'));
    [, $plain] = ApiToken::issue($admin->id, 'Claude');

    $result = json_decode((string) postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_activity', 'arguments' => ['source' => 'security']]], ['Authorization' => "Bearer {$plain}"])
        ->json('result.content.0.text'), true);

    expect($result['activity'][0])->toMatchArray(['source' => 'security', 'action' => 'login failed', 'name' => 'rina@example.com', 'note' => 'wrong password', 'ip' => '127.0.0.1']);
});

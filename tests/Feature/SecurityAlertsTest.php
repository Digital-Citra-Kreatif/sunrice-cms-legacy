<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Sunrice\Actions\Entries\TrashEntry;
use Sunrice\Mail\AccountSecurityNotice;
use Sunrice\Mail\SecurityAlert;
use Sunrice\Models\ActivityLog;
use Sunrice\Models\Form;
use Sunrice\Models\Setting;
use Sunrice\Permissions\SyncPermissions;
use Sunrice\Security\SecurityAlerts;
use Sunrice\Security\SecurityLog;
use Sunrice\Support\SiteSettings;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

/** Titles of the alerts queued to the security recipients. */
function securityAlertTitles(): array
{
    return Mail::queued(SecurityAlert::class)->map(fn (SecurityAlert $m) => $m->title)->values()->all();
}

function securityNoticeTitles(string $email): array
{
    return Mail::queued(AccountSecurityNotice::class, fn (AccountSecurityNotice $m) => $m->hasTo($email))->map(fn (AccountSecurityNotice $m) => $m->title)->values()->all();
}

function securityMember(string $email, array $permissions = []): User
{
    $user = User::query()->create(['name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('secret-pw')]);
    $role = Role::findOrCreate('role-'.strtok($email, '@'), 'web');
    $role->givePermissionTo(['sunrice.access-admin', ...$permissions]);
    $user->assignRole($role);

    return $user;
}

function securityLoginFrom(string $ip, string $email = 'rina@example.com'): void
{
    test()->withServerVariables(['REMOTE_ADDR' => $ip]);
    post('/cms/login', ['email' => $email, 'password' => 'secret-pw'])->assertRedirect();
    post('/cms/logout');
}

beforeEach(function () {
    Setting::set('site', []);
    Cache::forget(SiteSettings::CACHE_KEY);
    Mail::fake();
    app(SyncPermissions::class)->handle();
    // The recipient by default: a super admin.
    $boss = User::query()->create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => Hash::make('x')]);
    $boss->assignRole(Role::findOrCreate(config('sunrice.super_admin_role'), 'web'));
    $this->user = securityMember('rina@example.com');
    foreach (['sunrice-login|rina@example.com|127.0.0.1', 'sunrice-login-ip|127.0.0.1', 'sunrice-login-account|rina@example.com'] as $key) {
        RateLimiter::clear($key);
    }
});

it('alerts admins and tells the owner when an account gets locked, once per cooldown', function () {
    config(['sunrice.auth.throttle' => ['attempts' => 50, 'per_ip' => 50, 'per_account' => 2, 'account_lock_seconds' => 900]]);

    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);

    expect(securityAlertTitles())->toBe(['Account locked after wrong passwords'])
        ->and(securityNoticeTitles('rina@example.com'))->toBe(['Account locked after wrong passwords']);
    Mail::assertQueued(SecurityAlert::class, fn (SecurityAlert $m) => $m->hasTo('boss@example.com') && ! $m->hasTo('rina@example.com')
        && str_contains($m->details['what'], 'rina@example.com') && $m->details['ip'] === '127.0.0.1');
    expect(ActivityLog::query()->where('action', 'alert sent')->value('subject_label'))->toBe('Account locked after wrong passwords');

    // Locked again within the cooldown: no second email.
    RateLimiter::clear('sunrice-login-account|rina@example.com');
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    expect(securityAlertTitles())->toHaveCount(1);
});

it('alerts on one address trying many accounts', function () {
    config(['sunrice.auth.throttle' => ['attempts' => 50, 'per_ip' => 3, 'per_account' => 50]]);

    foreach (['a@x.com', 'b@x.com', 'c@x.com'] as $email) {
        post('/cms/login', ['email' => $email, 'password' => 'wrong']);
    }

    expect(securityAlertTitles())->toBe(['One address is trying many accounts']);
});

it('asks the person "was this you?" on a login from a new place, and tells admins for powerful accounts', function () {
    securityLoginFrom('198.51.100.1'); // first login: nothing to compare with
    securityLoginFrom('198.51.100.1');
    expect(securityNoticeTitles('rina@example.com'))->toBe([]);

    securityLoginFrom('203.0.113.7');
    expect(securityNoticeTitles('rina@example.com'))->toBe(['New login to your account'])
        ->and(securityAlertTitles())->toBe([]); // Rina can't manage users, roles or settings

    securityMember('ops@example.com', ['sunrice.users.edit']);
    securityLoginFrom('198.51.100.1', 'ops@example.com');
    securityLoginFrom('203.0.113.7', 'ops@example.com');
    expect(securityAlertTitles())->toBe(['An administrator logged in from a new place']);
});

it('alerts on a login after a long absence', function () {
    securityLoginFrom('198.51.100.1');
    ActivityLog::query()->where('action', 'logged in')->update(['created_at' => now()->subDays(120)]);

    securityLoginFrom('198.51.100.1');

    expect(securityAlertTitles())->toBe(['An account that wasn\'t used for a long time logged in']);
});

it('alerts when someone gains admin powers, through a role or a role\'s permissions', function () {
    actingAsSecondSuperAdmin();
    Role::findOrCreate('Writer', 'web')->givePermissionTo('sunrice.access-admin');
    Role::findOrCreate('Manager', 'web')->givePermissionTo(['sunrice.access-admin', 'sunrice.users.edit']);

    put("/cms/users/{$this->user->id}", ['roles' => ['Writer']])->assertSessionHasNoErrors();
    expect(securityAlertTitles())->toBe([]);

    put("/cms/users/{$this->user->id}", ['roles' => ['Writer', 'Manager']])->assertSessionHasNoErrors();
    expect(securityAlertTitles())->toBe(['Someone was given admin powers']);

    $writer = Role::findByName('Writer', 'web');
    put("/cms/roles/{$writer->id}", ['permissions' => ['sunrice.access-admin', 'sunrice.settings.edit']])->assertSessionHasNoErrors();
    expect(securityAlertTitles())->toBe(['Someone was given admin powers', 'A role was given admin powers']);
    $line = ActivityLog::query()->where('action', 'permissions changed')->firstOrFail();
    expect($line->properties['added'])->toBe(['sunrice.settings.edit']);
});

it('alerts when security is turned down, a token is created or a dangerous file is uploaded', function () {
    Storage::fake('public');
    actingAsSecondSuperAdmin();
    $settings = ['name' => 'Site', 'timezone' => 'UTC', 'homepage_entry_id' => null, 'locales' => ['main' => 'en', 'available' => ['en'], 'names' => []]];

    put('/cms/settings', [...$settings, 'security' => ['two_factor' => true]]);
    put('/cms/settings', [...$settings, 'security' => ['two_factor' => false], 'code' => ['head' => '<script></script>']]);
    post('/cms/ai-access', ['name' => 'Laptop']);
    post('/cms/assets', ['file' => UploadedFile::fake()->create('shell.php', 1)]);

    expect(securityAlertTitles())->toBe([
        'Two-factor login was turned off',
        'Code snippets were changed',
        'A new AI access token was created',
        'A dangerous file upload was blocked',
    ]);
});

it('alerts on bursts of removals, exports and refused pages, and on pruning the log', function () {
    config(['sunrice.security.alerts.mass_actions' => 3, 'sunrice.security.alerts.exports' => 2, 'sunrice.security.alerts.forbidden' => 2]);
    $admin = actingAsSecondSuperAdmin();
    $pages = createCollection('pages');
    foreach (['A', 'B', 'C'] as $title) {
        app(TrashEntry::class)->handle(createEntry($pages, $title));
    }
    $form = Form::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [], 'settings' => []]);
    get("/cms/forms/{$form->id}/submissions/export");
    get("/cms/forms/{$form->id}/submissions/export");
    post('/cms/activity/prune', ['days' => 0]);

    actingAs($this->user);
    get('/cms/users')->assertForbidden();
    get('/cms/settings')->assertForbidden();

    expect(securityAlertTitles())->toBe([
        'Many things removed in a short time',
        'Many exports in a short time',
        'Old activity log entries were deleted',
        'Someone keeps opening pages they may not see',
    ]);
    expect(ActivityLog::query()->where('action', 'many pages refused')->value('subject_label'))->toBe('Rina');
});

it('sends alerts to the chosen roles and addresses', function () {
    $editor = securityMember('ed@example.com');
    $role = $editor->roles->first();
    config(['sunrice.security.alerts.roles' => [$role->name], 'sunrice.security.alerts.emails' => ['IT@Example.com ']]);

    expect(app(SecurityAlerts::class)->recipients())->toBe(['ed@example.com', 'it@example.com']);

    config(['sunrice.security.alerts.roles' => [], 'sunrice.security.alerts.emails' => []]);
    securityMember('settings@example.com', ['sunrice.settings.edit']);
    expect(app(SecurityAlerts::class)->recipients())->toEqualCanonicalizing(['boss@example.com', 'settings@example.com']);
});

it('saves the alert settings and can turn alerts off', function () {
    actingAsSecondSuperAdmin();
    $settings = ['name' => 'Site', 'timezone' => 'UTC', 'homepage_entry_id' => null, 'locales' => ['main' => 'en', 'available' => ['en'], 'names' => []]];

    put('/cms/settings', [...$settings, 'security' => ['alerts' => true, 'alert_emails' => ['nope']]])->assertSessionHasErrors('security.alert_emails.0');
    put('/cms/settings', [...$settings, 'security' => ['alerts' => false, 'alert_roles' => [], 'alert_emails' => ['IT@example.com']]])->assertSessionHasNoErrors();
    get('/cms/settings')->assertInertia(fn (Assert $page) => $page
        ->where('settings.security.alerts', false)
        ->where('settings.security.alert_emails', ['it@example.com']));

    // A save without them (an older page) keeps them.
    put('/cms/settings', $settings)->assertSessionHasNoErrors();
    expect(config('sunrice.security.alerts.enabled'))->toBeFalse();

    put('/cms/settings', [...$settings, 'security' => ['two_factor' => false]]);
    Auth::logout();
    config(['sunrice.auth.throttle' => ['attempts' => 50, 'per_ip' => 50, 'per_account' => 1]]);
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    expect(securityAlertTitles())->toBe([])
        ->and(ActivityLog::query()->where('source', SecurityLog::SOURCE)->where('action', 'account locked')->exists())->toBeTrue();
});

/** A second super admin (the boss exists already), signed in. */
function actingAsSecondSuperAdmin(): User
{
    $admin = User::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('x')]);
    $admin->assignRole(config('sunrice.super_admin_role'));
    actingAs($admin);

    return $admin;
}

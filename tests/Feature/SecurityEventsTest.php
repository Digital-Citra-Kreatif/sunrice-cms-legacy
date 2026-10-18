<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Sunrice\Events\SecurityEventRecorded;
use Sunrice\Models\ActivityLog;
use Sunrice\Models\ApiToken;
use Sunrice\Models\Form;
use Sunrice\Models\Setting;
use Sunrice\Notifications\LoginCode;
use Sunrice\Permissions\SyncPermissions;
use Sunrice\Security\SecurityLog;
use Sunrice\Support\SiteSettings;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\put;

/** The security lines, oldest first (alerts have their own tests). */
function securityLines(): array
{
    return ActivityLog::query()->where('source', SecurityLog::SOURCE)->where('action', '!=', 'alert sent')->orderBy('id')->get()->all();
}

function securityActions(): array
{
    return array_map(fn (ActivityLog $l) => $l->action, securityLines());
}

beforeEach(function () {
    Setting::set('site', []);
    Cache::forget(SiteSettings::CACHE_KEY);
    app(SyncPermissions::class)->handle();
    $this->user = User::query()->create(['name' => 'Rina', 'email' => 'rina@example.com', 'password' => Hash::make('secret-pw')]);
    $role = Role::findOrCreate('member', 'web');
    $role->givePermissionTo('sunrice.access-admin');
    $this->user->assignRole($role);
    foreach (['sunrice-login|rina@example.com|127.0.0.1', 'sunrice-login-ip|127.0.0.1', 'sunrice-login-account|rina@example.com'] as $key) {
        RateLimiter::clear($key);
    }
});

it('records failed logins for the account typed, with the email, IP and browser', function () {
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong'], ['User-Agent' => 'Test browser'])->assertSessionHasErrors('email');
    post('/cms/login', ['email' => 'nobody@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');

    [$known, $unknown] = securityLines();
    expect($known->action)->toBe('login failed')
        ->and($known->user_id)->toBe($this->user->id)
        ->and($known->user_name)->toBe('Rina')
        ->and($known->subject_label)->toBe('rina@example.com')
        ->and($known->ip_address)->toBe('127.0.0.1')
        ->and($known->properties)->toMatchArray(['email' => 'rina@example.com', 'note' => 'wrong password', 'user_agent' => 'Test browser'])
        // No account: the email typed stands in for the user.
        ->and($unknown->user_id)->toBeNull()
        ->and($unknown->user_name)->toBe('nobody@example.com');
});

it('records logins and logouts', function () {
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertRedirect();
    post('/cms/logout')->assertRedirect();

    expect(securityActions())->toBe(['logged in', 'logged out'])
        ->and(securityLines()[0]->user_id)->toBe($this->user->id);
});

it('records a locked account, and blocked attempts at most once a minute', function () {
    config(['sunrice.auth.throttle' => ['attempts' => 50, 'per_ip' => 50, 'per_account' => 3, 'account_lock_seconds' => 900]]);

    foreach (range(1, 3) as $i) {
        post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    }
    // Blocked now: logged once, however many tries follow.
    foreach (range(1, 4) as $i) {
        post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertSessionHasErrors('email');
    }

    expect(securityActions())->toBe(['login failed', 'login failed', 'login failed', 'account locked', 'login blocked'])
        ->and(securityLines()[3]->properties['note'])->toContain('locked for 900 seconds');
});

it('records login code results', function () {
    config(['sunrice.auth.two_factor' => true]);
    Notification::fake();

    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertRedirect(route('sunrice.admin.login.code'));
    post('/cms/login/code', ['code' => '000000'])->assertSessionHasErrors('code');

    /** @var NotificationFake $fake */
    $fake = Notification::getFacadeRoot();
    $code = $fake->sent($this->user, LoginCode::class)->last()->code;
    post('/cms/login/code', ['code' => $code])->assertRedirect();

    expect(securityActions())->toBe(['login code failed', 'logged in'])
        ->and(securityLines()[1]->properties['note'])->toBe('with a login code')
        ->and(securityLines()[0]->user_id)->toBe($this->user->id);
});

it('records password reset requests and resets', function () {
    Notification::fake();

    post('/cms/forgot-password', ['email' => 'rina@example.com']);
    post('/cms/forgot-password', ['email' => 'nobody@example.com']);
    $token = Password::broker()->createToken($this->user);
    post('/cms/reset-password', ['token' => $token, 'email' => 'rina@example.com', 'password' => 'new-secret-pw', 'password_confirmation' => 'new-secret-pw'])
        ->assertRedirect(route('sunrice.admin.login'));

    $lines = securityLines();
    expect(securityActions())->toBe(['password reset requested', 'password reset requested', 'password reset'])
        ->and($lines[0]->user_id)->toBe($this->user->id)
        ->and($lines[1]->properties['note'])->toBe('no account with this email')
        ->and($lines[2]->subject_id)->toBe((string) $this->user->id);
});

it('records an AI token used from a new IP', function () {
    $this->user->givePermissionTo('sunrice.ai-access');
    [$token, $plain] = ApiToken::issue($this->user->id, 'Claude');
    $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];

    postJson('/mcp', $call, ['Authorization' => "Bearer {$plain}"])->assertOk();
    postJson('/mcp', $call, ['Authorization' => "Bearer {$plain}"])->assertOk();
    expect(securityLines())->toBe([]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
    postJson('/mcp', $call, ['Authorization' => "Bearer {$plain}"])->assertOk();

    expect(securityActions())->toBe(['token used from new IP'])
        ->and(securityLines()[0]->subject_label)->toBe('AI token “Claude”')
        ->and(securityLines()[0]->properties['note'])->toBe('from 203.0.113.9 (before: 127.0.0.1)')
        ->and($token->fresh()->last_used_ip)->toBe('203.0.113.9');
});

it('records dangerous uploads, exports and weakened settings', function () {
    Storage::fake('public');
    actingAsSuperAdmin();

    post('/cms/assets', ['file' => UploadedFile::fake()->create('shell.php', 1)])->assertSessionHasErrors();
    // Only the dangerous kinds: a type that just isn't allowed is a mistake.
    config(['sunrice.assets.allowed_extensions' => ['jpg']]);
    post('/cms/assets', ['file' => UploadedFile::fake()->create('notes.docx', 1)])->assertSessionHasErrors();

    $form = Form::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [], 'settings' => []]);
    get("/cms/forms/{$form->id}/submissions/export")->assertOk();
    $pages = createCollection('pages');
    get("/cms/collections/{$pages->handle}/entries/export")->assertOk();

    $settings = ['name' => 'Site', 'timezone' => 'UTC', 'homepage_entry_id' => null, 'locales' => ['main' => 'en', 'available' => ['en'], 'names' => []]];
    put('/cms/settings', [...$settings, 'security' => ['two_factor' => true]])->assertSessionHasNoErrors();
    put('/cms/settings', [...$settings, 'security' => ['two_factor' => false], 'code' => ['head' => '<script src="//evil.example/x.js"></script>']])->assertSessionHasNoErrors();
    Auth::logout(); // as on the server's console
    artisan('sunrice:two-factor', ['state' => 'on'])->assertSuccessful();

    expect(securityActions())->toBe([
        'upload blocked', 'exported', 'exported',
        'two-factor turned on', 'two-factor turned off', 'code snippets changed', 'two-factor turned on',
    ]);
    $lines = securityLines();
    expect($lines[0]->properties['note'])->toBe('shell.php: .php files are never accepted')
        ->and($lines[1]->properties['note'])->toBe('Contact submissions (CSV, 0 rows)')
        ->and($lines[5]->properties['note'])->toBe('head')
        // From the console: nobody signed in.
        ->and($lines[6]->user_id)->toBeNull()
        ->and($lines[6]->user_name)->toBeNull();
});

it('shows security events in the activity log with their own source', function () {
    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);
    Auth::logout();
    actingAsSuperAdmin();

    get('/cms/activity?filters[source]=security')->assertInertia(fn (Assert $page) => $page
        ->has('rows.data', 1)
        ->where('rows.data.0.source', 'Security')
        ->where('rows.data.0.activity', 'Login failed: rina@example.com')
        ->where('rows.data.0.details', 'wrong password; IP 127.0.0.1')
        ->where('filters', fn ($filters) => collect($filters)->firstWhere('key', 'source')['options'][3]['label'] === 'Security'));
});

it('fires an event and can copy to a log channel, also with the activity log off', function () {
    Event::fake([SecurityEventRecorded::class]);
    config(['sunrice.activity.enabled' => false, 'sunrice.security.log_channel' => 'security-test', 'logging.channels.security-test' => ['driver' => 'single', 'path' => storage_path('logs/security-test.log')]]);
    Log::spy();

    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'wrong']);

    expect(securityLines())->toBe([]);
    Event::assertDispatched(SecurityEventRecorded::class, fn (SecurityEventRecorded $e) => $e->action === 'login failed'
        && $e->user?->is($this->user) && $e->ip === '127.0.0.1' && $e->line === null);
    Log::shouldHaveReceived('channel')->with('security-test');
});

it('never stops a login when the log can\'t be written', function () {
    config(['sunrice.security.log_channel' => 'missing-channel']);
    actingAs($this->user);
    Auth::logout();

    post('/cms/login', ['email' => 'rina@example.com', 'password' => 'secret-pw'])->assertRedirect(route('sunrice.admin.dashboard'));
});

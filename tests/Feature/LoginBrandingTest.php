<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Actions\Assets\UploadAsset;
use Sunrice\SunriceServiceProvider;
use Sunrice\Support\Branding;
use Workbench\App\Models\User;

use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

/** Signed in as the (one) super admin. */
function asLoginAdmin(): void
{
    $admin = User::query()->where('email', 'admin@example.com')->first();
    $admin === null ? actingAsSuperAdmin() : test()->actingAs($admin);
}

/** Settings → Branding → Login page, saved as an administrator who then logs out. */
function saveLoginBranding(array $login): void
{
    asLoginAdmin();
    put('/cms/settings', siteSettingsForLogin(['branding' => ['name' => 'Acme Studio', 'login' => $login]]))->assertSessionHasNoErrors();
    Auth::logout();
}

function siteSettingsForLogin(array $overrides = []): array
{
    return array_replace_recursive([
        'name' => 'Acme',
        'timezone' => 'UTC',
        'homepage_entry_id' => null,
        'locales' => ['main' => 'en', 'available' => ['en'], 'names' => []],
    ], $overrides);
}

it('shows the built-in login wording until it is changed, without a Sunrice signature', function () {
    get('/cms/login')->assertOk()
        ->assertDontSee('Powered by')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('branding.login.layout', 'split')
            ->where('branding.login.title', 'Log in to Sunrice')
            ->where('branding.login.headline', "Good content.\nBeautifully managed.")
            ->where('branding.login.image', null));
});

it('saves the login page texts, layout and image', function () {
    Storage::fake('public');
    asLoginAdmin();
    $image = app(UploadAsset::class)->handle(UploadedFile::fake()->image('studio.jpg', 1200, 800));

    saveLoginBranding([
        'layout' => 'centered',
        'eyebrow' => '  Welcome back  ',
        'headline' => "Make it.\nShip it.",
        'text' => 'The Acme newsroom.',
        'footer' => '',
        'image' => $image->id,
        'title' => 'Sign in to the newsroom',
        'intro' => 'Use your work email.',
    ]);

    get('/cms/login')->assertInertia(fn (Assert $page) => $page
        ->where('branding.login.layout', 'centered')
        ->where('branding.login.eyebrow', 'Welcome back')
        ->where('branding.login.headline', "Make it.\nShip it.")
        ->where('branding.login.text', 'The Acme newsroom.')
        // Left empty: the built-in wording.
        ->where('branding.login.footer', Branding::LOGIN_DEFAULTS['footer'])
        ->where('branding.login.image', $image->url())
        ->where('branding.login.title', 'Sign in to the newsroom')
        ->where('branding.login.intro', 'Use your work email.'));
});

it('names the panel in the default login title and keeps login settings an older page does not send', function () {
    saveLoginBranding(['title' => 'Hello there']);

    // A save without login values (e.g. an older admin page) keeps them.
    asLoginAdmin();
    put('/cms/settings', siteSettingsForLogin(['branding' => ['name' => 'Acme Studio']]))->assertSessionHasNoErrors();
    expect(Branding::login()['title'])->toBe('Hello there');

    put('/cms/settings', siteSettingsForLogin(['branding' => ['name' => 'Acme Studio', 'login' => ['title' => '']]]))->assertSessionHasNoErrors();
    expect(Branding::login()['title'])->toBe('Log in to Acme Studio');
});

it('rejects unknown layouts, missing images and overlong texts', function () {
    asLoginAdmin();

    put('/cms/settings', siteSettingsForLogin(['branding' => ['login' => [
        'layout' => 'sideways',
        'image' => 999,
        'headline' => str_repeat('a', 121),
    ]]]))->assertSessionHasErrors(['branding.login.layout', 'branding.login.image', 'branding.login.headline']);
});

it('uses the app\'s own login template when one is published', function () {
    $dir = sys_get_temp_dir().'/sunrice-login-'.uniqid();
    mkdir($dir.'/auth', 0777, true);
    file_put_contents($dir.'/auth/login.blade.php', 'Custom login for {{ $branding[\'name\'] }}: {{ $branding[\'login\'][\'title\'] }} → {{ $action }} {{ $errors->first(\'email\') }}');
    View::prependNamespace('sunrice', $dir);

    get('/cms/login')->assertOk()
        ->assertSee('Custom login for Sunrice: Log in to Sunrice → '.route('sunrice.admin.login.store'));

    // Wrong password: back to the custom template with the error.
    User::query()->create(['name' => 'A', 'email' => 'a@x.com', 'password' => Hash::make('secret-pw')]);
    post('/cms/login', ['email' => 'a@x.com', 'password' => 'wrong'], ['referer' => url('/cms/login')])
        ->assertRedirect(url('/cms/login'));
    get('/cms/login')->assertSee(__('auth.failed'));
});

it('publishes a starter login template that works as is', function () {
    $paths = ServiceProvider::pathsToPublish(SunriceServiceProvider::class, 'sunrice-login');
    expect($paths)->toHaveCount(1)
        ->and(array_values($paths)[0])->toBe(resource_path('views/vendor/sunrice/auth/login.blade.php'))
        ->and(array_keys($paths)[0])->toBeFile();

    // Rendered from the stubs folder, as if it had been published.
    View::prependNamespace('sunrice', dirname(__DIR__, 2).'/stubs');

    get('/cms/login')->assertOk()
        ->assertSee('<form method="POST" action="'.route('sunrice.admin.login.store').'">', false)
        ->assertSee('name="_token"', false)
        ->assertSee('name="email"', false)
        ->assertSee('name="password"', false)
        ->assertSee('Good content.<br />', false)
        ->assertSee(route('sunrice.admin.password.request'), false);

    saveLoginBranding(['layout' => 'centered', 'title' => 'Sign in']);
    get('/cms/login')->assertSee('<title>Sign in</title>', false)->assertDontSee('class="panel"', false);
});

<?php

declare(strict_types=1);

namespace Sunrice\Http\Controllers\Admin\Auth;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View as ViewFactory;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Auth\LoginThrottle;
use Sunrice\Auth\TwoFactorLogin;
use Sunrice\Security\AccountGuard;
use Sunrice\Security\SecurityLog;
use Sunrice\Support\Branding;
use Throwable;

class LoginController extends Controller
{
    /**
     * The login screen: the app's own Blade template when it has one
     * (`vendor:publish --tag=sunrice-login` copies a starter to
     * resources/views/vendor/sunrice/auth/login.blade.php), else the
     * built-in screen.
     */
    public function create(Request $request): Response|View
    {
        /** @var view-string $template */
        $template = 'sunrice::auth.login';
        if (ViewFactory::exists($template)) {
            return ViewFactory::make($template, [
                'branding' => Branding::shared(),
                'action' => route('sunrice.admin.login.store'),
                'forgotPasswordUrl' => route('sunrice.admin.password.request'),
                'status' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
            ]);
        }

        return Inertia::render('Auth/Login');
    }

    public function store(Request $request, TwoFactorLogin $twoFactor, LoginThrottle $throttle, SecurityLog $security, AccountGuard $accounts): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['boolean'],
        ]);

        $ip = (string) $request->ip();
        if (($blocked = $throttle->blocked($credentials['email'], $ip)) !== null) {
            // Once a minute per email and IP: an attack shouldn't flood the log.
            if (Cache::add('sunrice-login-blocked-logged|'.mb_strtolower($credentials['email']).'|'.$ip, true, 60)) {
                $security->record('login blocked', SecurityLog::accountFor($credentials['email']), $credentials['email'], [
                    'email' => $credentials['email'],
                    'scope' => $blocked['scope'],
                    'note' => "too many attempts ({$blocked['scope']})",
                ]);
            }

            throw ValidationException::withMessages([
                'email' => $blocked['seconds'] > 120
                    ? __('Too many login attempts. Try again in :minutes minutes.', ['minutes' => (int) ceil($blocked['seconds'] / 60)])
                    : __('Too many login attempts. Try again in :seconds seconds.', ['seconds' => $blocked['seconds']]),
            ]);
        }

        /** @var SessionGuard $guard */
        $guard = Auth::guard(config('sunrice.auth.guard', 'web'));
        $remember = (bool) ($credentials['remember'] ?? false);
        $login = ['email' => $credentials['email'], 'password' => $credentials['password']];

        // Two-factor: check the password without logging in, then email a
        // code and ask for it on the next screen.
        $passwordOk = TwoFactorLogin::enabled() ? $guard->validate($login) : $guard->attempt($login, $remember);
        if (! $passwordOk) {
            $throttle->failed($credentials['email'], $ip);

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        // Locked by an administrator: the right password isn't enough.
        $user = $guard->getLastAttempted();
        if ($accounts->isLocked($user)) {
            if ($guard->check()) {
                $guard->logout();
            }
            $security->record('login blocked', $user instanceof Model ? $user : null, $credentials['email'], [
                'email' => $credentials['email'],
                'note' => 'the account is locked by an administrator',
            ]);

            throw ValidationException::withMessages([
                'email' => __('This account is locked. Ask an administrator to unlock it.'),
            ]);
        }

        $throttle->succeeded($credentials['email'], $ip);

        if (TwoFactorLogin::enabled()) {
            if (($seconds = $twoFactor->lockedFor($user)) > 0) {
                $security->record('login blocked', $user instanceof Model ? $user : null, $credentials['email'], [
                    'email' => $credentials['email'],
                    'note' => 'too many wrong login codes',
                ]);

                throw ValidationException::withMessages([
                    'email' => __('Too many wrong login codes. Try again in :minutes minutes.', ['minutes' => (int) ceil($seconds / 60)]),
                ]);
            }

            try {
                $twoFactor->start($request, $user, $remember);
            } catch (Throwable $e) {
                report($e);

                throw ValidationException::withMessages([
                    'email' => __('We couldn\'t email your login code. Ask an administrator to check the mail (SMTP) settings.'),
                ]);
            }

            return redirect()->route('sunrice.admin.login.code');
        }

        $request->session()->regenerate();
        $user = $guard->user();
        $security->record('logged in', $user instanceof Model ? $user : null, $credentials['email'], ['email' => $credentials['email']]);

        return redirect()->intended(route('sunrice.admin.dashboard'));
    }

    public function destroy(Request $request, SecurityLog $security): RedirectResponse
    {
        $user = Auth::guard(config('sunrice.auth.guard', 'web'))->user();
        if ($user instanceof Model) {
            $security->record('logged out', $user);
        }
        Auth::guard(config('sunrice.auth.guard', 'web'))->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('sunrice.admin.login');
    }
}

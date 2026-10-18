<?php

declare(strict_types=1);

namespace Sunrice\Http\Controllers\Admin\Auth;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Sunrice\Notifications\ResetAdminPassword;
use Sunrice\Security\SecurityLog;

/**
 * Forgot/reset password via Laravel's Password broker for the
 * configured user model.
 */
class PasswordResetController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    public function store(Request $request, SecurityLog $security): RedirectResponse
    {
        $email = (string) $request->validate(['email' => ['required', 'email']])['email'];
        $account = SecurityLog::accountFor($email);
        $security->record('password reset requested', $account, $email, [
            'email' => $email,
            'note' => $account === null ? 'no account with this email' : 'reset link emailed',
        ]);

        Password::broker()->sendResetLink(
            $request->only('email'),
            fn ($user, string $token) => $user->notify(new ResetAdminPassword($token)),
        );

        // The same answer whether or not the address has an account (or was
        // just sent a link), so the form can't be used to find admin emails.
        return back()->with('success', __('If an account exists for that email, a password reset link is on its way.'));
    }

    public function edit(Request $request, string $token): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $token,
            'email' => (string) $request->query('email', ''),
        ]);
    }

    public function update(Request $request, SecurityLog $security): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::broker()->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, string $password) use ($security): void {
                $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
                event(new PasswordReset($user));
                $security->record('password reset', $user instanceof Model ? $user : null);
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }

        return redirect()->route('sunrice.admin.login')->with('success', __($status));
    }
}

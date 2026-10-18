<?php

declare(strict_types=1);

namespace Sunrice\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Sunrice\Security\AccountGuard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the session of a locked account, or one started before an
 * administrator signed the account out everywhere (AccountGuard).
 */
class EnsureAccountActive
{
    public function __construct(protected AccountGuard $accounts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard(config('sunrice.auth.guard', 'web'));
        $user = $guard->user();

        if ($user !== null && ! $this->accounts->sessionAllowed($request, $user)) {
            $locked = $this->accounts->isLocked($user);
            if (method_exists($guard, 'logout')) {
                $guard->logout();
            }
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('sunrice.admin.login')->with('error', $locked
                ? __('This account is locked. Ask an administrator to unlock it.')
                : __('You were signed out. Please log in again.'));
        }

        return $next($request);
    }
}

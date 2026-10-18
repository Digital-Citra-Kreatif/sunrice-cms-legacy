<?php

declare(strict_types=1);

namespace Sunrice\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Sunrice\Policies\UserPolicy;
use Sunrice\Security\AccountGuard;

/**
 * Users → a user → Security: sign out everywhere, revoke AI tokens, lock
 * and unlock. Needs the right to edit the user.
 */
class UserSecurityController extends Controller
{
    use AuthorizesRequests;

    public function __construct(protected AccountGuard $accounts) {}

    public function signOut(Request $request, int|string $user): RedirectResponse
    {
        $user = $this->user($user);
        $deleted = $this->accounts->signOutEverywhere($user);

        if (UserPolicy::isSelf($request->user(), $user)) {
            return back()->with('success', 'You were signed out on your other devices.');
        }

        return back()->with('success', $deleted === null
            ? "{$this->name($user)} was signed out everywhere."
            : "{$this->name($user)} was signed out everywhere ({$deleted} ".Str::plural('session', $deleted).').');
    }

    public function revokeTokens(int|string $user): RedirectResponse
    {
        $user = $this->user($user);
        $count = $this->accounts->revokeTokens($user);

        return back()->with('success', $count === 0 ? 'There were no AI access tokens to revoke.' : "{$count} AI access ".Str::plural('token', $count).' revoked.');
    }

    public function lock(Request $request, int|string $user): RedirectResponse
    {
        $user = $this->user($user);
        if (UserPolicy::isSelf($request->user(), $user)) {
            return back()->with('error', 'You cannot lock your own account.');
        }
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:250']]);

        $this->accounts->lock($user, $validated['reason'] ?? null);

        return back()->with('success', "{$this->name($user)} is locked and was signed out everywhere.");
    }

    public function unlock(int|string $user): RedirectResponse
    {
        $user = $this->user($user);
        $this->accounts->unlock($user);

        return back()->with('success', "{$this->name($user)} can log in again.");
    }

    protected function user(int|string $id): Model
    {
        $model = config('sunrice.auth.user_model');
        $user = $model::findOrFail($id);
        $this->authorize('update', $user);

        return $user;
    }

    protected function name(Model $user): string
    {
        return (string) ($user->getAttribute('name') ?? $user->getAttribute('email'));
    }
}

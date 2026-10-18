<?php

declare(strict_types=1);

namespace Sunrice\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Sunrice\Auth\LoginThrottle;
use Sunrice\Models\AccountSecurity;
use Sunrice\Models\ApiToken;
use Throwable;

/**
 * What an administrator can do about an account that may be in the wrong
 * hands: sign it out everywhere, revoke its AI tokens, and lock it (no
 * login, no admin pages, no AI tokens until unlocked).
 *
 * Signing out works with any session driver: sessions started before the
 * sign-out end on their next admin page (EnsureAccountActive), and the
 * "remember me" cookies stop working. With the database session driver
 * the other sessions are also deleted right away.
 */
class AccountGuard
{
    /** Session key: when this session logged in (a Unix time). */
    public const LOGIN_AT = 'sunrice.login_at';

    public function __construct(protected SecurityLog $security) {}

    public function state(Model|Authenticatable $user): ?AccountSecurity
    {
        return AccountSecurity::query()->where('user_id', $this->key($user))->first();
    }

    public function isLocked(Model|Authenticatable $user): bool
    {
        return AccountSecurity::query()->where('user_id', $this->key($user))->whereNotNull('locked_at')->exists();
    }

    /** Whether this request's session may stay signed in as `$user`. */
    public function sessionAllowed(Request $request, Model|Authenticatable $user): bool
    {
        $state = $this->state($user);
        if ($state === null) {
            return true;
        }
        if ($state->locked_at !== null) {
            return false;
        }
        if ($state->signed_out_at === null || ! $request->hasSession()) {
            return true;
        }

        return (int) $request->session()->get(self::LOGIN_AT, 0) >= $state->signed_out_at->getTimestamp();
    }

    /**
     * End the account's sessions and "remember me" logins. Signing out
     * yourself keeps the current session. Returns how many sessions were
     * deleted (database session driver), or null with other drivers.
     */
    public function signOutEverywhere(Model $user, bool $record = true): ?int
    {
        $current = $this->isCurrentUser($user) ? request()->session() : null;
        $now = now();
        AccountSecurity::query()->updateOrCreate(['user_id' => $user->getKey()], ['signed_out_at' => $now]);
        $current?->put(self::LOGIN_AT, $now->getTimestamp());

        $deleted = null;
        if (config('session.driver') === 'database') {
            try {
                $deleted = DB::connection(config('session.connection'))->table((string) config('session.table', 'sessions'))
                    ->where('user_id', $user->getKey())
                    ->when($current !== null, fn ($q) => $q->where('id', '!=', $current->getId()))
                    ->delete();
            } catch (Throwable $e) {
                Log::warning('Sunrice: could not delete sessions: '.$e->getMessage());
            }
        }

        // A new remember token: "remember me" cookies stop working.
        if ($user instanceof Authenticatable && $user->getRememberTokenName() !== '') {
            try {
                $user->newQuery()->whereKey($user->getKey())->update([$user->getRememberTokenName() => Str::random(60)]);
            } catch (Throwable $e) {
                Log::warning('Sunrice: could not reset the remember token: '.$e->getMessage());
            }
        }

        if ($record) {
            $this->security->record('signed out everywhere', $user, null, array_filter([
                'note' => $deleted === null ? null : "{$deleted} ".Str::plural('session', $deleted).' ended',
            ]));
        }

        return $deleted;
    }

    /** Delete the account's AI access tokens; how many. */
    public function revokeTokens(Model $user, bool $record = true): int
    {
        $count = ApiToken::query()->where('user_id', $user->getKey())->delete();
        if ($record && $count > 0) {
            $this->security->record('tokens revoked', $user, null, ['note' => "{$count} AI access ".Str::plural('token', $count)]);
        }

        return $count;
    }

    /** Lock the account and sign it out everywhere. */
    public function lock(Model $user, ?string $reason = null): void
    {
        $by = auth(config('sunrice.auth.guard', 'web'))->user();
        AccountSecurity::query()->updateOrCreate(['user_id' => $user->getKey()], [
            'locked_at' => now(),
            'locked_by' => $by instanceof Model ? Str::limit((string) ($by->getAttribute('name') ?? $by->getAttribute('email')), 250, '') : null,
            'locked_reason' => $reason === null || trim($reason) === '' ? null : Str::limit(trim($reason), 250, ''),
        ]);
        $this->signOutEverywhere($user, record: false);
        $this->security->record('account locked by admin', $user, null, array_filter(['note' => $reason === null || trim($reason) === '' ? null : trim($reason)]));
    }

    /** Unlock: also forgets a lock after too many wrong passwords. */
    public function unlock(Model $user): void
    {
        AccountSecurity::query()->where('user_id', $user->getKey())->update(['locked_at' => null, 'locked_by' => null, 'locked_reason' => null]);
        $email = $user->getAttribute('email');
        if (is_string($email)) {
            app(LoginThrottle::class)->clearAccount($email);
        }
        $this->security->record('account unlocked', $user);
    }

    protected function isCurrentUser(Model $user): bool
    {
        $current = auth(config('sunrice.auth.guard', 'web'))->user();

        return $current !== null && request()->hasSession() && (string) $current->getAuthIdentifier() === (string) $user->getKey();
    }

    protected function key(Model|Authenticatable $user): mixed
    {
        return $user instanceof Model ? $user->getKey() : $user->getAuthIdentifier();
    }
}

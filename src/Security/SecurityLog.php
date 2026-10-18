<?php

declare(strict_types=1);

namespace Sunrice\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Sunrice\Events\SecurityEventRecorded;
use Sunrice\Models\ActivityLog;
use Throwable;

/**
 * Security events: logins, failed and blocked logins, locked accounts,
 * login codes, password resets, AI tokens used from a new IP, blocked
 * uploads, exports and weakened settings.
 *
 * They go in the activity log with the source "security" (filterable on
 * Manage → Activity log), unlike other lines also when nobody is signed
 * in yet (a failed login). With `sunrice.security.log_channel` set they
 * are also written to that log channel, for server tools that watch
 * logs. Each fires SecurityEventRecorded.
 */
class SecurityLog
{
    public const SOURCE = 'security';

    /**
     * Record an event. `$user` is the account it concerns (for a failed
     * login, the account of the email typed, if any); `$label` names it
     * when there is no account (the email typed) or it's about something
     * else (a token, a form).
     *
     * @param  array<string, mixed>  $properties  e.g. ['note' => 'wrong password', 'email' => …]
     */
    public function record(string $action, ?Model $user = null, ?string $label = null, array $properties = []): ?ActivityLog
    {
        $request = request();
        $ip = $request->route() === null ? null : $request->ip();
        $agent = $request->route() === null ? null : $request->userAgent();
        if ($agent !== null && $agent !== '') {
            $properties['user_agent'] = Str::limit($agent, 250, '');
        }

        $label ??= $user === null ? null : static::nameOf($user);

        $line = null;
        if ((bool) config('sunrice.activity.enabled', true)) {
            try {
                // The person acting: whoever is signed in (an admin turning
                // off two-factor), else the account concerned (logging in).
                $actor = auth(config('sunrice.auth.guard', 'web'))->user();
                $actor = $actor instanceof Model ? $actor : $user;

                $line = ActivityLog::query()->create([
                    'user_id' => $actor?->getKey(),
                    // No account and nobody signed in: the email typed, or "System" (console).
                    'user_name' => $actor === null
                        ? (isset($properties['email']) ? Str::limit((string) $properties['email'], 250, '') : null)
                        : static::nameOf($actor),
                    'action' => Str::limit($action, 30, ''),
                    'subject_type' => 'account',
                    'subject_id' => $user === null ? null : (string) $user->getKey(),
                    'subject_label' => $label === null ? null : Str::limit($label, 250, ''),
                    'properties' => $properties === [] ? null : $properties,
                    'ip_address' => $ip,
                    'source' => static::SOURCE,
                    'via' => null,
                    'created_at' => now(),
                ]);
            } catch (Throwable $e) {
                // Never stop the login (or whatever is happening) over the log.
                Log::warning('Sunrice security log: '.$e->getMessage());
            }
        }

        $channel = config('sunrice.security.log_channel');
        if (is_string($channel) && $channel !== '') {
            try {
                Log::channel($channel)->info("Sunrice security: {$action}", [
                    'account' => $label,
                    'user_id' => $user?->getKey(),
                    'ip' => $ip,
                    ...$properties,
                ]);
            } catch (Throwable $e) {
                Log::warning('Sunrice security log channel: '.$e->getMessage());
            }
        }

        try {
            SecurityEventRecorded::dispatch($action, $user, $label, $properties, $ip, $line);
        } catch (Throwable $e) {
            report($e);
        }

        return $line;
    }

    /** The account with this login email, if any. */
    public static function accountFor(string $email): ?Model
    {
        $model = config('sunrice.auth.user_model');
        if (! is_string($model) || ! class_exists($model) || trim($email) === '') {
            return null;
        }

        try {
            $user = $model::query()->where('email', $email)->first();
        } catch (Throwable) {
            return null;
        }

        return $user instanceof Model ? $user : null;
    }

    protected static function nameOf(Model $user): string
    {
        $name = $user->getAttribute('name') ?? $user->getAttribute('email');
        if ($name === null && $user instanceof Authenticatable) {
            $name = '#'.$user->getAuthIdentifier();
        }

        return Str::limit((string) ($name ?? '#'.$user->getKey()), 250, '');
    }
}

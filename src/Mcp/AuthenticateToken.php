<?php

declare(strict_types=1);

namespace Sunrice\Mcp;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Sunrice\Activity\ActivityLogger;
use Sunrice\Models\ApiToken;
use Sunrice\Security\AccountGuard;
use Sunrice\Security\SecurityLog;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs the MCP request in as the owner of the bearer token, so every
 * tool runs with that user's permissions. The user also needs the
 * "Connect AI agents" permission (sunrice.ai-access).
 */
class AuthenticateToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = ApiToken::findValid((string) $request->bearerToken());
        $user = $token === null ? null : $token->user;

        if ($token === null || ! $user instanceof Authenticatable) {
            return response()->json(['error' => 'Missing or invalid access token. Create one in the admin under AI access.'], 401)
                ->header('WWW-Authenticate', 'Bearer');
        }
        if (! method_exists($user, 'can') || ! $user->can('sunrice.ai-access')) {
            return response()->json(['error' => 'This user may not connect AI agents (permission "Connect AI agents").'], 403);
        }

        if (app(AccountGuard::class)->isLocked($user)) {
            return response()->json(['error' => 'This account is locked. Ask an administrator to unlock it.'], 403);
        }

        Auth::guard(config('sunrice.auth.guard', 'web'))->setUser($user);
        Auth::shouldUse(config('sunrice.auth.guard', 'web'));
        // The activity log shows these changes as the AI agent's, by token name.
        app(ActivityLogger::class)->actingVia('ai', $token->name);
        $request->attributes->set('sunrice.api_token_name', $token->name);

        // A token used from a new IP may have been copied: a security event.
        $ip = (string) $request->ip();
        if ($token->last_used_ip !== null && $token->last_used_ip !== $ip) {
            app(SecurityLog::class)->record('token used from new IP', $user, "AI token “{$token->name}”", [
                'token' => $token->name,
                'note' => "from {$ip} (before: {$token->last_used_ip})",
            ]);
        }

        // At most once a minute, not on every call (and whenever the IP changes).
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute()) || $token->last_used_ip !== $ip) {
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip])->saveQuietly();
        }

        return $next($request);
    }
}

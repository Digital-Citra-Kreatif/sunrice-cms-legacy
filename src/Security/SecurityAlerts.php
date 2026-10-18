<?php

declare(strict_types=1);

namespace Sunrice\Security;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Sunrice\Events\SecurityEventRecorded;
use Sunrice\Mail\AccountSecurityNotice;
use Sunrice\Mail\SecurityAlert;
use Sunrice\Models\ActivityLog;
use Throwable;

/**
 * Rules that turn security events (SecurityLog) and unusual activity into
 * email alerts (Settings → Security): a locked account, password
 * spraying, a login from a new IP or after a long absence, someone gaining
 * access to users, roles or settings, security turned down, a dangerous
 * upload, and bursts of deletes, exports or refused pages.
 *
 * Each rule says why it fired. The same alert (rule and account) is sent
 * once per `security.alerts.cooldown_minutes`, and each one sent is
 * recorded as an "alert sent" security event.
 */
class SecurityAlerts
{
    /** Permissions that give power over people, settings or the log itself. */
    public const PRIVILEGED_PERMISSIONS = [
        'sunrice.users.create', 'sunrice.users.edit', 'sunrice.users.delete',
        'sunrice.roles.create', 'sunrice.roles.edit', 'sunrice.roles.delete',
        'sunrice.settings.edit', 'sunrice.ai-access', 'sunrice.activity.prune',
    ];

    /** Activity log actions that remove content from the site. */
    public const DESTRUCTIVE_ACTIONS = ['deleted', 'trashed', 'unpublished', 'forceDeleted'];

    public function __construct(protected SecurityLog $log) {}

    public static function enabled(): bool
    {
        return (bool) config('sunrice.security.alerts.enabled', true);
    }

    /** Listener: a security event was recorded. */
    public function handle(SecurityEventRecorded $event): void
    {
        if (! static::enabled() || $event->action === 'alert sent') {
            return;
        }

        try {
            $this->check($event);
        } catch (Throwable $e) {
            // An alert that can't be worked out must not break the request.
            report($e);
        }
    }

    protected function check(SecurityEventRecorded $e): void
    {
        $account = $e->label ?? 'unknown account';
        $note = (string) ($e->properties['note'] ?? '');

        match ($e->action) {
            'account locked' => $this->alert('account-locked', $account, 'Account locked after wrong passwords', $e,
                "Someone kept typing wrong passwords for {$account}, from different places. {$note}.",
                'If the account owner didn\'t do this, someone is guessing the password. Make sure the account has a strong password, and consider turning on two-factor login.',
                owner: $e->user),
            'login blocked' => ($e->properties['scope'] ?? null) === 'ip'
                ? $this->alert('password-spraying', (string) $e->ip, 'One address is trying many accounts', $e,
                    "The address {$e->ip} tried passwords for many different accounts and was blocked. The last one was {$account}.",
                    'This is how password-guessing tools work. Nothing to do if all accounts have strong passwords; consider blocking the address in your firewall.')
                : null,
            'logged in' => $this->loggedIn($e),
            'roles changed' => $this->rolesChanged($e),
            'permissions changed' => $this->permissionsChanged($e),
            'two-factor turned off' => $this->alert('two-factor-off', 'site', 'Two-factor login was turned off', $e,
                'Logins to the admin no longer need an emailed code.',
                'If nobody on your team meant to do this, turn it back on in Settings → Security and check who changed it in the activity log.'),
            'code snippets changed' => $this->alert('code-snippets', 'site', 'Code snippets were changed', $e,
                "The code printed on every page of the site changed ({$note}).",
                'Snippets can run script on every page. Check that the new code comes from a provider you trust (analytics, a tag manager…).'),
            'token created' => $this->alert('token-created', $account, 'A new AI access token was created', $e,
                "{$account} was created. Whoever holds it can work in the admin as its owner.",
                'If nobody on your team created it, revoke it under AI access and change the owner\'s password.'),
            'token used from new IP' => $this->alert('token-new-ip', $account, 'An AI token was used from a new place', $e,
                "{$account} was used {$note}.",
                'If nobody on your team moved to a new network or computer, the token may have been copied. Revoke it under AI access.',
                owner: $e->user),
            'upload blocked' => $this->alert('upload-blocked', (string) ($e->user?->getKey() ?? $e->ip), 'A dangerous file upload was blocked', $e,
                "Someone tried to upload {$note}.",
                'Uploading scripts or programs is a common way to take over a website. If the person who tried doesn\'t know why, their account may be in someone else\'s hands.'),
            'exported' => $this->counted('exports', $e, 60, (int) config('sunrice.security.alerts.exports', 5),
                'Many exports in a short time', 'downloaded :count CSV exports within an hour (the last: '.$note.').',
                'Exports copy content and form submissions (personal data) out of the site. Check that this was expected.'),
            default => null,
        };
    }

    /** A new IP for this person, or the first login in a long time. */
    protected function loggedIn(SecurityEventRecorded $e): void
    {
        if ($e->user === null || $e->ip === null) {
            return;
        }

        $earlier = ActivityLog::query()
            ->where('source', SecurityLog::SOURCE)->where('action', 'logged in')
            ->where('subject_id', (string) $e->user->getKey())
            ->when($e->line !== null, fn (Builder $q) => $q->where('id', '<', $e->line?->id));
        $last = (clone $earlier)->latest('id')->first();
        if ($last === null) {
            return; // A first login (or the first since security events were added).
        }

        $days = (int) config('sunrice.security.alerts.dormant_days', 90);
        if ($days > 0 && $last->created_at !== null && $last->created_at->lt(now()->subDays($days))) {
            $this->alert('dormant', (string) $e->user->getKey(), 'An account that wasn\'t used for a long time logged in', $e,
                "{$e->label} logged in for the first time since {$last->created_at->toFormattedDateString()}.",
                'Unused accounts are an easy target. If the person no longer needs access, remove their account or roles.');
        }

        if (! (clone $earlier)->where('ip_address', $e->ip)->exists()) {
            // The person always hears about it; admins when the account holds power.
            $this->notifyOwner($e->user, 'new-ip', 'New login to your account', $e,
                "Your account just logged in from {$e->ip}, an address it hasn't used before.");
            if (static::isPrivileged($e->user)) {
                $this->alert('new-ip', (string) $e->user->getKey(), 'An administrator logged in from a new place', $e,
                    "{$e->label} logged in from {$e->ip}, an address this account hasn't used before. The account can manage users, roles or settings.",
                    'If the person doesn\'t recognise this login, change their password, sign them out and check the activity log for what was done.');
            }
        }
    }

    protected function rolesChanged(SecurityEventRecorded $e): void
    {
        $added = array_values(array_filter((array) ($e->properties['added'] ?? []), fn ($role) => static::roleIsPrivileged((string) $role)));
        if ($added !== []) {
            $this->alert('privilege', (string) ($e->user?->getKey() ?? $e->label), 'Someone was given admin powers', $e,
                "{$e->label} was given ".(count($added) === 1 ? 'the role' : 'the roles').' '.implode(', ', $added).', which can manage users, roles or settings.',
                'If this wasn\'t planned, remove the role and check who made the change in the activity log.');
        }
    }

    protected function permissionsChanged(SecurityEventRecorded $e): void
    {
        $added = array_values(array_intersect((array) ($e->properties['added'] ?? []), static::PRIVILEGED_PERMISSIONS));
        if ($added !== []) {
            $this->alert('privilege', (string) $e->label, 'A role was given admin powers', $e,
                "{$e->label} can now: ".implode(', ', $added).'. Everyone with this role gained these powers.',
                'If this wasn\'t planned, take the permissions away again and check who made the change in the activity log.');
        }
    }

    /**
     * Listener: an activity log line was written. Bursts of removals by one
     * person or AI agent, and the log itself being pruned.
     */
    public function activity(ActivityLog $line): void
    {
        if (! static::enabled() || $line->source === SecurityLog::SOURCE) {
            return;
        }

        try {
            if ($line->action === 'pruned' && $line->subject_type === 'system') {
                $this->alert('pruned', 'log', 'Old activity log entries were deleted', null,
                    ($line->user_name ?? 'Someone').' deleted activity log entries older than '.($line->properties['days'] ?? '?').' days.',
                    'Pruning is normal housekeeping, but deleting recent entries can hide what someone did. Check that this was planned.');
            }
            if (in_array($line->action, static::DESTRUCTIVE_ACTIONS, true)) {
                $who = ($line->user_name ?? 'System').($line->source === 'ai' ? ' (AI agent'.($line->via ? ' · '.$line->via : '').')' : '');
                $limit = (int) config('sunrice.security.alerts.mass_actions', 20);
                $count = $this->hit("mass|{$line->user_id}|{$line->source}|{$line->via}", 10);
                if ($limit > 0 && $count === $limit) {
                    $this->alert('mass-actions', "{$line->user_id}|{$line->source}|{$line->via}", 'Many things removed in a short time', null,
                        "{$who} deleted, trashed or unpublished {$count} things within 10 minutes.",
                        'This can be a cleanup, or an account (or AI agent) in the wrong hands. Check the activity log; trashed entries can be restored.');
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** A page was refused (403) to a signed-in person. */
    public function forbidden(Request $request): void
    {
        $user = $request->user();
        if (! static::enabled() || ! $user instanceof Model) {
            return;
        }

        try {
            $limit = (int) config('sunrice.security.alerts.forbidden', 15);
            $count = $this->hit('forbidden|'.$user->getKey(), 10);
            if ($limit > 0 && $count === $limit) {
                $this->log->record('many pages refused', $user, null, ['note' => "{$count} pages refused within 10 minutes; the last: {$request->path()}"]);
                $this->alert('forbidden', (string) $user->getKey(), 'Someone keeps opening pages they may not see', null,
                    $this->nameOf($user)." was refused {$count} admin pages within 10 minutes (the last: /{$request->path()}).",
                    'People rarely do this by accident. It can be someone exploring what the account can reach. Ask them, and check the activity log.');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The recipients: users with the chosen roles (none chosen: super admins
     * and everyone who can edit settings) plus the extra addresses.
     *
     * @return array<int, string>
     */
    public function recipients(): array
    {
        /** @var class-string<Model> $model */
        $model = config('sunrice.auth.user_model');
        $roles = array_values(array_filter((array) config('sunrice.security.alerts.roles', [])));

        $settings = fn (Builder $q) => $q->where('name', 'sunrice.settings.edit');
        $users = $roles !== []
            ? $model::query()->whereHas('roles', fn (Builder $q) => $q->whereIn('name', $roles))
            // Super admins, and settings editors through a role or directly.
            : $model::query()
                ->whereHas('roles', fn (Builder $q) => $q->where('name', config('sunrice.super_admin_role'))->orWhereHas('permissions', $settings))
                ->orWhereHas('permissions', $settings);

        $emails = [...$users->pluck('email')->all(), ...(array) config('sunrice.security.alerts.emails', [])];

        return array_values(array_unique(array_filter(array_map(fn ($email) => is_string($email) ? mb_strtolower(trim($email)) : '', $emails))));
    }

    public static function isPrivileged(Model $user): bool
    {
        if (method_exists($user, 'hasRole') && $user->hasRole(config('sunrice.super_admin_role'))) {
            return true;
        }

        return method_exists($user, 'hasAnyPermission') && $user->hasAnyPermission(...static::PRIVILEGED_PERMISSIONS);
    }

    public static function roleIsPrivileged(string $name): bool
    {
        if ($name === config('sunrice.super_admin_role')) {
            return true;
        }
        $role = Role::query()->where('name', $name)->first();

        return $role !== null && $role->permissions()->whereIn('name', static::PRIVILEGED_PERMISSIONS)->exists();
    }

    /** Alert once the same person passed `$limit` in `$minutes` minutes. */
    protected function counted(string $rule, SecurityEventRecorded $e, int $minutes, int $limit, string $title, string $what, string $advice): void
    {
        $actor = auth(config('sunrice.auth.guard', 'web'))->id() ?? $e->ip;
        $count = $this->hit("{$rule}|{$actor}", $minutes);
        if ($limit > 0 && $count === $limit) {
            $name = $e->line?->user_name ?? 'Someone';
            $this->alert($rule, (string) $actor, $title, $e, $name.' '.str_replace(':count', (string) $count, $what), $advice);
        }
    }

    /** Count one more in a window of `$minutes`; returns the count. */
    protected function hit(string $key, int $minutes): int
    {
        $key = 'sunrice-security-count|'.$key;
        Cache::add($key, 0, now()->addMinutes($minutes));

        return (int) Cache::increment($key);
    }

    /**
     * Email the recipients, unless the same alert went out recently.
     */
    protected function alert(string $rule, string $about, string $title, ?SecurityEventRecorded $event, string $what, string $advice, ?Model $owner = null): void
    {
        $cooldown = max(1, (int) config('sunrice.security.alerts.cooldown_minutes', 60));
        if (! Cache::add('sunrice-security-alert|'.$rule.'|'.$about, true, now()->addMinutes($cooldown))) {
            return;
        }

        $recipients = $this->recipients();
        $details = [
            'what' => $what,
            'advice' => $advice,
            'ip' => $event?->ip,
            'browser' => $event?->properties['user_agent'] ?? null,
            'when' => now()->toDayDateTimeString(),
        ];
        if ($recipients !== []) {
            try {
                Mail::to($recipients)->queue(new SecurityAlert($title, $details));
            } catch (Throwable $e) {
                Log::error('Sunrice security alert not sent: '.$e->getMessage(), ['alert' => $title]);
            }
        }
        if ($owner !== null) {
            $this->notifyOwner($owner, $rule, $title, $event, $what);
        }

        $this->log->record('alert sent', null, $title, [
            'rule' => $rule,
            'note' => count($recipients).' '.(count($recipients) === 1 ? 'recipient' : 'recipients'),
        ]);
    }

    /** Tell the person whose account it is ("Was this you?"). */
    protected function notifyOwner(Model $owner, string $rule, string $title, ?SecurityEventRecorded $event, string $what): void
    {
        $email = $owner->getAttribute('email');
        if (! is_string($email) || $email === '' || ! Cache::add('sunrice-security-owner|'.$rule.'|'.$owner->getKey().'|'.$event?->ip, true, now()->addMinutes(max(1, (int) config('sunrice.security.alerts.cooldown_minutes', 60))))) {
            return;
        }

        try {
            Mail::to($email)->queue(new AccountSecurityNotice($title, $what, $event?->ip, $event?->properties['user_agent'] ?? null));
        } catch (Throwable $e) {
            Log::error('Sunrice security notice not sent: '.$e->getMessage());
        }
    }

    protected function nameOf(Model $user): string
    {
        return (string) ($user->getAttribute('name') ?? $user->getAttribute('email') ?? '#'.$user->getKey());
    }
}

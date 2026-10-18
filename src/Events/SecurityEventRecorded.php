<?php

declare(strict_types=1);

namespace Sunrice\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Events\Dispatchable;
use Sunrice\Models\ActivityLog;

/**
 * A security event was recorded (SecurityLog): a login, a failed login,
 * a locked account, a password reset, an AI token used from a new IP…
 * `$user` is the account it concerns, when known; `$line` is the
 * activity log line, or null when the activity log is turned off.
 */
class SecurityEventRecorded
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $properties
     */
    public function __construct(
        public readonly string $action,
        public readonly ?Model $user,
        public readonly ?string $label,
        public readonly array $properties,
        public readonly ?string $ip,
        public readonly ?ActivityLog $line,
    ) {}
}

<?php

declare(strict_types=1);

namespace Sunrice\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An account's security state (Sunrice\Security\AccountGuard): locked by
 * an administrator, and when it was last signed out everywhere.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon|null $locked_at
 * @property string|null $locked_by
 * @property string|null $locked_reason
 * @property Carbon|null $signed_out_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AccountSecurity extends Model
{
    protected $table = 'sunrice_account_security';

    protected $guarded = [];

    protected $casts = [
        'locked_at' => 'datetime',
        'signed_out_at' => 'datetime',
    ];
}

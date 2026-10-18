<?php

declare(strict_types=1);

namespace Sunrice\Console;

use Illuminate\Console\Command;
use Sunrice\Security\AccountGuard;
use Sunrice\Security\SecurityLog;

/**
 * sunrice:unlock — unlocks an account from the server: the way back in
 * when the only administrators are locked (by someone else, or after too
 * many wrong passwords).
 */
class UnlockAccountCommand extends Command
{
    protected $signature = 'sunrice:unlock {email : The account\'s login email}';

    protected $description = 'Unlock an admin account (locked by an administrator or after wrong passwords)';

    public function handle(AccountGuard $accounts): int
    {
        $email = (string) $this->argument('email');
        $user = SecurityLog::accountFor($email);
        if ($user === null) {
            $this->components->error("No account with the email {$email}.");

            return self::FAILURE;
        }

        $accounts->unlock($user);
        $this->components->info("{$email} can log in again.");

        return self::SUCCESS;
    }
}

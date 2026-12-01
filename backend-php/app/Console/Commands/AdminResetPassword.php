<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AsksAdminDetails;
use App\Services\Security;
use App\Support\Identifiers;
use App\Support\Roles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Sets a new password for an ADMIN account, from the server (review of #132).
 * The usual way is Forgot password on the admin login, with the code sent to
 * the admin's email. This is the fallback for when that email doesn't arrive:
 * forgot-password always answers 202, even if sending failed. Another admin
 * can't do it through the API (PUT /api/admin/users/{id} refuses a password for
 * an admin or for any account with an email).
 *
 * Same hidden prompt as admin:create; every older session of that admin ends.
 *
 *   php artisan admin:reset-password you@gmail.com
 */
class AdminResetPassword extends Command
{
    use AsksAdminDetails;

    protected $signature = 'admin:reset-password {email : The admin account\'s email}';

    protected $description = 'Set a new password for an admin account (asked at a hidden prompt)';

    public function handle(): int
    {
        $email = Identifiers::normalize((string) $this->argument('email'));
        $user = Identifiers::findAccount($email);
        if ($user === null || $user->role !== Roles::ADMIN) {
            // Students and staff reset through Forgot password or the admin user screen.
            $this->error("$email is not an admin account.");

            return self::FAILURE;
        }
        if ($this->needsATerminal() || ! $this->confirmDatabase()) {
            return self::FAILURE;
        }
        $password = $this->askNewPassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $user->forceFill([
            'password_hash' => Security::hashPassword($password),
            'token_version' => (int) $user->token_version + 1,   // older sessions end
        ])->save();
        Log::info('Admin password reset from the server', ['user_id' => $user->id]);   // never the password

        $this->info("New password set for admin #{$user->id} ($email). Older sessions are logged out.");

        return self::SUCCESS;
    }
}

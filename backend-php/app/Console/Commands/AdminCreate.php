<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\AsksAdminDetails;
use App\Models\User;
use App\Rules\NoNulByte;
use App\Services\Security;
use App\Support\Identifiers;
use App\Support\Roles;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Makes an Archive admin account (decided 30 Nov): the 5 team members log in on
 * the admin login page with a PERSONAL email, never a NUML one, so an admin
 * account and a student account are never the same thing. There is no admin
 * signup page, so this command is the only way in.
 *
 * The password is typed at a hidden prompt and only its bcrypt hash is saved:
 * it is never an argument (shell history), never in a seeder, never in git.
 * Each admin should run it for themselves, or change the password afterwards.
 * A lost password: Forgot password on the admin login (code to this email), or
 * php artisan admin:reset-password on the server.
 *
 *   php artisan admin:create you@gmail.com "Your Name"
 */
class AdminCreate extends Command
{
    use AsksAdminDetails;

    protected $signature = 'admin:create {email : A personal (non-NUML) email; also the login} {name : The name shown in the app}';

    protected $description = 'Create an admin account (personal email, password asked at a hidden prompt)';

    /**
     * Any NUML domain or subdomain: numl.edu.pk, numls.edu.pk, numlit.edu.pk,
     * isb.numl.edu.pk... Broad on purpose: a campus we don't know yet is still
     * NUML, and NUML addresses are for student accounts (review of #132).
     */
    private const NUML_DOMAIN = '/(^|\.)numl[a-z]*\.edu\.pk$/D';

    public function handle(): int
    {
        $email = Identifiers::normalize((string) $this->argument('email'));
        $name = trim((string) $this->argument('name'));

        $nameErrors = Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:100', new NoNulByte]])->errors();
        if ($nameErrors->isNotEmpty()) {
            $this->error('The name must be 1 to 100 characters, with no NUL byte.');

            return self::FAILURE;
        }
        if (strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("\"$email\" is not an email address (150 characters at most).");

            return self::FAILURE;
        }
        if (preg_match(self::NUML_DOMAIN, substr(strrchr($email, '@'), 1))) {
            $this->error('Admins use a personal email, not a NUML one: a NUML email is for your student account.');

            return self::FAILURE;
        }
        if (Identifiers::findAccount($email) !== null) {   // its identifier or its email
            $this->error("$email already has an account. This command never turns an existing account into an admin: use another email.");

            return self::FAILURE;
        }
        if ($this->needsATerminal()) {
            return self::FAILURE;
        }

        // A typo would send this account's reset codes to a stranger's inbox. Asked
        // before the database question (admin:reset-password has no such step: its
        // email must already be an admin's), so a mistyped email stops early.
        if (Identifiers::normalize((string) $this->ask('Type the email again')) !== $email) {
            $this->error('The two emails are not the same. Nothing was saved.');

            return self::FAILURE;
        }
        if (! $this->confirmDatabase()) {
            return self::FAILURE;
        }
        $password = $this->askNewPassword();
        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $user = new User;
            $user->forceFill([
                'name' => $name,
                'identifier' => $email,        // log in with the email
                'email' => $email,             // Forgot password sends the code here
                // email_verified_at stays NULL: no code proved this inbox. Nothing
                // depends on it; it records that this email was typed, not verified.
                'password_hash' => Security::hashPassword($password),
                'role' => Roles::ADMIN,
                'is_active' => true,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            $this->error("$email already has an account.");   // made between the check and now

            return self::FAILURE;
        }

        // In the log of the machine that ran it (see admin:reset-password); never the password.
        Log::info('Admin created from the command line', ['user_id' => $user->id, 'email' => $email]);
        $this->info("Admin #{$user->id} created: $email. Log in on the admin login page.");

        return self::SUCCESS;
    }
}

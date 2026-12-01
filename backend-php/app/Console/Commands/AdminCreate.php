<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Rules\MaxBytes;
use App\Rules\NoNulByte;
use App\Services\Security;
use App\Support\Identifiers;
use App\Support\Roles;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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
 *
 *   php artisan admin:create you@gmail.com "Your Name"
 */
class AdminCreate extends Command
{
    protected $signature = 'admin:create {email : A personal (non-NUML) email; also the login} {name : The name shown in the app}';

    protected $description = 'Create an admin account (personal email, password asked at a hidden prompt)';

    /** numl.edu.pk, numls.edu.pk, numlit.edu.pk and their subdomains. */
    private const NUML_DOMAIN = '/(^|\.)numl[a-z]*\.edu\.pk$/D';

    public function handle(): int
    {
        $email = Identifiers::normalize((string) $this->argument('email'));
        $name = trim((string) $this->argument('name'));

        if ($name === '' || mb_strlen($name) > 100) {
            $this->error('The name must be 1 to 100 characters.');

            return self::FAILURE;
        }
        if (strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("\"$email\" is not an email address.");

            return self::FAILURE;
        }
        if (preg_match(self::NUML_DOMAIN, substr(strrchr($email, '@'), 1))) {
            $this->error('Admins use a personal email, not a NUML one: a NUML email is for your student account.');

            return self::FAILURE;
        }
        if (Identifiers::findAccount($email) !== null) {
            $this->error("$email already has an account.");

            return self::FAILURE;
        }

        if (! $this->input->isInteractive()) {
            $this->error('Run this in a terminal: the password is asked at a hidden prompt.');

            return self::FAILURE;
        }
        // Which database, so nobody makes an account on staging by mistake (.env's DB_URL).
        $this->line('Database: '.DB::connection()->getDriverName().' / '.DB::connection()->getDatabaseName());

        $password = (string) $this->secret('Password (8+ characters, not shown)');
        $errors = Validator::make(['password' => $password],
            ['password' => ['required', 'string', 'min:8', new MaxBytes, new NoNulByte]])->errors();
        if ($errors->isNotEmpty()) {
            $this->error($errors->first('password'));

            return self::FAILURE;
        }
        if ((string) $this->secret('Type it again') !== $password) {
            $this->error('The two passwords are not the same. Nothing was saved.');

            return self::FAILURE;
        }

        try {
            $user = new User;
            $user->forceFill([
                'name' => $name,
                'identifier' => $email,        // log in with the email
                'email' => $email,             // forgot-password and admin resets need it
                'password_hash' => Security::hashPassword($password),
                'role' => Roles::ADMIN,
                'is_active' => true,
            ])->save();
        } catch (UniqueConstraintViolationException) {
            $this->error("$email already has an account.");   // made between the check and now

            return self::FAILURE;
        }

        $this->info("Admin #{$user->id} created: $email. Log in on the admin login page.");

        return self::SUCCESS;
    }
}

<?php

namespace App\Console\Commands\Concerns;

use App\Rules\MaxBytes;
use App\Rules\NoNulByte;
use App\Services\Security;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The prompts admin:create and admin:reset-password share: which database, and a
 * new password typed twice at a hidden prompt. Each returns null when the person
 * stops or the input is refused; the message has been printed already.
 */
trait AsksAdminDetails
{
    /**
     * Shows driver, host and database name, then asks before anything is written,
     * so nobody makes or resets an admin on staging by mistake (.env's DB_URL):
     * "mysql / timetable_php" can be the same name on a laptop and on staging.
     */
    protected function confirmDatabase(): bool
    {
        $db = DB::connection();
        $host = (string) ($db->getConfig('host') ?? '');
        $this->line('Database: '.$db->getDriverName().' / '.($host !== '' ? $host.' / ' : '').$db->getDatabaseName());
        if (! $this->confirm('Write to this database?', false)) {
            $this->warn('Nothing was saved.');

            return false;
        }

        return true;
    }

    /** The new password, asked twice at a hidden prompt; null if refused or mismatched. */
    protected function askNewPassword(): ?string
    {
        // false: never fall back to a VISIBLE prompt if the terminal can't hide input.
        $min = Security::ADMIN_MIN_PASSWORD;
        $password = (string) $this->secret("Password ($min+ characters, not shown)", false);
        $errors = Validator::make(['password' => $password],
            ['password' => ['required', 'string', "min:$min", new MaxBytes, new NoNulByte]])->errors();
        if ($errors->isNotEmpty()) {
            $this->error($errors->first('password'));

            return null;
        }
        if ((string) $this->secret('Type it again', false) !== $password) {
            $this->error('The two passwords are not the same. Nothing was saved.');

            return null;
        }

        return $password;
    }

    /** Refuses to run without a terminal: the password can't be typed then. */
    protected function needsATerminal(): bool
    {
        if ($this->input->isInteractive()) {
            return false;
        }
        $this->error('Run this in a terminal: the password is asked at a hidden prompt.');

        return true;
    }
}

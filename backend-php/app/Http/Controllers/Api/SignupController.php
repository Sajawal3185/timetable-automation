<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Exceptions\EmailException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SignupRequest;
use App\Http\Resources\UserResource;
use App\Models\Department;
use App\Models\PendingSignup;
use App\Models\Section;
use App\Models\Teacher;
use App\Models\User;
use App\Rules\MaxBytes;
use App\Rules\NoNulByte;
use App\Services\EmailCodes;
use App\Services\EmailSender;
use App\Services\Security;
use App\Support\Identifiers;
use App\Support\Roles;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Self-signup and forgot password (#93's routers/signup.py). All public.
 *
 * There is no university roster, so the NUML inbox is the proof: a 6-digit code
 * is emailed and must be typed back. The role is never sent: the email decides
 * (config/timetable.php "signup", decided 28 Nov). A student email
 * (numl-f24-26789@numls.edu.pk, numl-isb-f25-23367@numlit.edu.pk) makes a
 * student; a student domain address that fits no student pattern is refused.
 * name@numl.edu.pk (signup.staff_domains) makes a teacher with no approval
 * step (decided 3 Dec; the Timetable's signup page, the Archive's is for
 * students). Signup never makes anyone more than a teacher: a coordinator or an
 * admin makes a HOD (admins only by `php artisan admin:create`), and a
 * coordinator or an admin links a teacher account to its teacher record, unless
 * the department's teachers list already has that email (then it links itself).
 * SIGNUP_STAFF_DOMAINS= (empty) closes teacher signup at once, open signups too.
 */
class SignupController extends Controller
{
    use DetectsConcurrencyErrors;

    /** One local part (no space, no second @), then the domain. */
    private const EMAIL_SHAPE = '/^[^@\s]+@([a-z0-9.-]+)$/D';

    private const ALREADY_REGISTERED = 'This email already has an account. Log in instead.';

    private const ROLL_TAKEN = 'This roll number already has an account. Log in instead, or ask an admin if it is not yours.';

    private const SIGNUP_EXPIRED = 'This signup has expired. Start again.';

    private const BUSY = 'The server is busy right now. Try the same code again in a moment.';

    /** verify() retries a deadlock this many times in all (DB::transaction attempts). */
    public const VERIFY_ATTEMPTS = 3;

    private const CANT_SEND = "We couldn't send the email right now. Try again in a minute.";

    private const RESET_SENT = 'If that account exists, we sent a code to its email.';

    public function __construct(private EmailSender $mail) {}

    /**
     * Departments and sections for the signup dropdowns, and whether teacher
     * signup is open: staff_signup is false when SIGNUP_STAFF_DOMAINS is empty,
     * and staff_domains lists the email endings it takes. The Timetable's signup
     * page reads both, so it hides its form when signup is closed and never
     * hard-codes a domain.
     *
     * @unauthenticated
     */
    public function options(): JsonResponse
    {
        return response()->json([
            'departments' => Department::orderBy('name')->get()->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'code' => $d->code]),
            'sections' => Section::orderBy('name')->get()->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'department_id' => $s->department_id]),
            'staff_signup' => config('timetable.signup.staff_domains') !== [],
            'staff_domains' => config('timetable.signup.staff_domains'),
        ]);
    }

    /**
     * Starts a signup: a code is emailed. Nothing is an account yet; a new
     * signup replaces an unfinished one for the same email.
     *
     * @unauthenticated
     */
    public function signup(SignupRequest $request): JsonResponse
    {
        $data = $request->validated();
        $email = $this->numlEmail($data['email']);
        $dept = Department::find($data['department_id']) ?? abort(422, 'Choose your department.');

        $pending = ['email' => $email, 'name' => trim($data['name']), 'department_id' => $dept->id];
        $sysId = $this->studentSysId($email);
        if ($sysId !== null) {
            $section = isset($data['section_id']) ? Section::find($data['section_id']) : null;
            if ($section === null || $section->department_id !== $dept->id) {
                abort(422, 'Choose a section of your department.');
            }
            $roll = Identifiers::normalize($data['roll_number'] ?? '');
            if (! preg_match(Identifiers::ROLL_NUMBER_PATTERN, $roll)) {
                abort(422, 'Roll number should look like se-9244330.');
            }
            $pending += ['kind' => 'student', 'identifier' => explode('@', $email)[0],   // numl-f24-26789
                'section_id' => $section->id, 'roll_number' => $roll, 'sys_id' => $sysId];
        } else {
            // One mailbox, one account: name+x@numl.edu.pk reaches name@'s inbox, so
            // + would let one person make several teacher accounts (review of #138).
            if (str_contains(explode('@', $email)[0], '+')) {
                abort(400, 'Use your NUML email as it is, without a "+" part.');
            }
            $pending += ['kind' => 'staff', 'identifier' => $email];                     // staff log in with the email
        }

        if ($this->emailTaken($email, $pending['identifier'])) {
            abort(409, self::ALREADY_REGISTERED);
        }
        if (isset($pending['roll_number']) && $this->rollTaken($pending['roll_number'])) {
            abort(409, self::ROLL_TAKEN);
        }
        // Signup sends an email too, so it shares resend-code's one-a-minute
        // limit; otherwise anyone could flood someone's inbox through here.
        if (EmailCodes::sentRecently($email, 'signup')) {
            abort(429, EmailCodes::WAIT_A_MINUTE);
        }

        $pending['password_hash'] = Security::hashPassword($data['password']);
        $pending['created_at'] = EmailCodes::now();
        try {
            $this->sendInTransaction($email, 'signup', function () use ($email, $pending) {
                PendingSignup::where('email', $email)->delete();
                PendingSignup::create($pending);
            });
        } catch (QueryException $e) {
            // Two signups for one email at the same moment: the unique indexes on
            // pending_signups.email and email_codes (email, purpose) turn the second
            // away, or MySQL picks it as a deadlock victim. Anything else is a bug.
            if (! $e instanceof UniqueConstraintViolationException && ! $this->causedByConcurrencyError($e)) {
                throw $e;
            }
            abort(409, 'A signup for this email is already in progress.');
        }

        return response()->json(['email' => $email, 'kind' => $pending['kind'], 'expires_in' => EmailCodes::CODE_MINUTES * 60], 202);
    }

    /**
     * The code from the email: the account is created and logged in.
     *
     * @unauthenticated
     */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:150'], 'code' => ['required', 'string', 'max:20']]);
        $email = $this->numlEmail($data['email']);
        $pending = $this->openSignup($email) ?? abort(400, self::SIGNUP_EXPIRED);
        $code = EmailCodes::check($email, 'signup', $data['code']);   // outside the transaction: see EmailCodes::check
        if ($this->emailTaken($email, $pending->identifier)) {
            abort(409, self::ALREADY_REGISTERED);
        }
        if ($pending->roll_number !== null && $this->rollTaken($pending->roll_number)) {   // taken since signup
            abort(409, self::ROLL_TAKEN);
        }

        try {
            // 3 attempts: MySQL may pick this insert as a deadlock victim because of a
            // signup for ANOTHER email touching the same index pages. That is no reason
            // to tell this person their email is taken, so Laravel retries it (review
            // of #128). The pending row is deleted with a query, not $pending->delete():
            // after a rolled-back attempt the model already thinks it is gone, and a
            // retry would skip the delete.
            $user = DB::transaction(function () use ($pending, $code) {
                $user = new User;
                $user->forceFill([
                    'name' => $pending->name, 'identifier' => $pending->identifier, 'email' => $pending->email,
                    'email_verified_at' => EmailCodes::now(), 'password_hash' => $pending->password_hash,
                    'role' => $pending->kind === 'student' ? Roles::STUDENT : Roles::TEACHER,
                    'department_id' => $pending->department_id, 'section_id' => $pending->section_id,
                    'roll_number' => $pending->roll_number, 'sys_id' => $pending->sys_id, 'is_active' => true,
                ])->save();
                // A coordinator's teachers list may have this email already: link that
                // record (the department lists' rules: same department, nothing linked yet).
                Teacher::linkByEmail($user);
                PendingSignup::where('email', $pending->email)->delete();
                EmailCodes::consume($code);   // single use; 400 and a rollback if a resend replaced it

                return $user->fresh();
            }, self::VERIFY_ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            // Another verify won the race; the unique indexes on email, identifier
            // and roll_number turned this one away. Say which.
            abort(409, $pending->roll_number !== null && $this->rollTaken($pending->roll_number)
                ? self::ROLL_TAKEN : self::ALREADY_REGISTERED);
        } catch (QueryException|DeadlockException $e) {
            // Still a deadlock after every attempt: the database is busy, not the email
            // taken. Nothing was saved (the code and the signup are still there), so
            // the same code works on the next try. Anything else is a bug.
            if (! $this->causedByConcurrencyError($e)) {
                throw $e;
            }
            abort(503, self::BUSY);
        }

        return $this->loggedIn($user);
    }

    /**
     * A new signup code (at most once a minute).
     *
     * @unauthenticated
     */
    public function resend(Request $request): JsonResponse
    {
        $email = $this->numlEmail($request->validate(['email' => ['required', 'string', 'max:150']])['email']);
        if ($this->openSignup($email) === null) {
            abort(400, self::SIGNUP_EXPIRED);
        }
        if (EmailCodes::sentRecently($email, 'signup')) {
            abort(429, EmailCodes::WAIT_A_MINUTE);
        }
        try {
            $this->sendInTransaction($email, 'signup');
        } catch (QueryException $e) {
            // Two resends at the same moment: the other one is sending the code (a
            // deadlock or the unique index on email_codes, as in signup and forgot).
            if (! $e instanceof UniqueConstraintViolationException && ! $this->causedByConcurrencyError($e)) {
                throw $e;
            }
            abort(429, EmailCodes::WAIT_A_MINUTE);
        }

        return response()->json([], 202);
    }

    /**
     * Emails a reset code. Always the same answer, whatever happens (even if the
     * email fails), so it can't reveal which accounts exist.
     *
     * @unauthenticated
     */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:150']]);
        $user = Identifiers::findAccount($data['identifier']);
        if ($user && $user->email && $user->is_active && ! EmailCodes::sentRecently($user->email, 'reset')) {
            try {
                $this->sendInTransaction($user->email, 'reset');
            } catch (ApiException $e) {
                // Only the two expected refusals: locked (429, EmailCodes::issue) and the
                // email failing (503, already logged). The answer stays the same; anything
                // else is a bug and must surface.
                if (! in_array($e->status, [429, 503], true)) {
                    throw $e;
                }
            } catch (QueryException $e) {
                // Two first requests at the same moment: the unique index on email_codes
                // (email, purpose) lets one insert; the other's code is being sent already.
                if (! $e instanceof UniqueConstraintViolationException && ! $this->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }

        return response()->json(['detail' => self::RESET_SENT], 202);
    }

    /**
     * Sets a new password with the emailed code; every older token stops working.
     *
     * @unauthenticated
     */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:150'],
            'code' => ['required', 'string', 'max:20'],
            'new_password' => ['required', 'string', 'min:8', new MaxBytes, new NoNulByte],
        ]);
        $user = Identifiers::findAccount($data['identifier']);
        if (! $user || ! $user->email || ! $user->is_active) {
            abort(400, EmailCodes::WRONG_CODE);   // same answer as a wrong code: no account probing
        }
        $code = EmailCodes::check($user->email, 'reset', $data['code']);
        // Checked only after the code, so this answer can't tell anyone which
        // accounts are admins. The code is not used up: try again with a longer one.
        if (mb_strlen($data['new_password']) < Security::minPassword($user->role)) {   // 12 for an admin
            abort(422, 'An admin password needs at least '.Security::minPassword($user->role).' characters.');
        }

        DB::transaction(function () use ($user, $code, $data) {
            $user->forceFill([
                'password_hash' => Security::hashPassword($data['new_password']),
                'token_version' => (int) $user->token_version + 1,   // older tokens stop working
            ])->save();
            EmailCodes::consume($code);   // single use; 400 and a rollback if a new code replaced it
        });

        return response()->json(['detail' => 'Password changed. You can log in now.']);
    }

    // ------------------------------------------------------------------ helpers

    /** The lowercased email, if it is on a signup domain (student, or staff when open); otherwise 400. */
    private function numlEmail(string $raw): string
    {
        $email = Identifiers::normalize($raw);
        $staff = config('timetable.signup.staff_domains');
        $domains = [...config('timetable.signup.student_domains'), ...$staff];
        if (! preg_match(self::EMAIL_SHAPE, $email, $m) || ! in_array($m[1], $domains, true)) {
            abort(400, $staff === []
                ? 'Signup is for students. Use your NUML student email (ending in @'.implode(' or @', $domains).').'
                : 'Use your NUML email (ending in @'.implode(', @', $domains).').');
        }

        return $email;
    }

    /**
     * The sys id if the email fits a student pattern; null for a staff address.
     * A student-domain address that fits no pattern is refused (400): it is not a
     * teacher, and guessing a role for it would hand out the wrong one.
     */
    private function studentSysId(string $email): ?string
    {
        foreach (config('timetable.signup.student_patterns') as $pattern) {
            if (preg_match($pattern, $email, $m)) {
                return $m['sysid'];
            }
        }
        if (in_array(substr(strrchr($email, '@'), 1), config('timetable.signup.student_domains'), true)) {
            abort(400, 'This student email is not in a format we know. It should look like '
                .'numl-f24-26789@numls.edu.pk or numl-isb-f25-23367@numlit.edu.pk.');
        }

        return null;
    }

    private function emailTaken(string $email, string $identifier): bool
    {
        return User::where('email', $email)->orWhere('identifier', $identifier)->orWhere('identifier', $email)->exists();
    }

    /**
     * One account per roll number. A roster student's identifier IS their roll
     * number (se-9244330), so both columns are checked.
     */
    private function rollTaken(string $roll): bool
    {
        return User::where('roll_number', $roll)->orWhere('identifier', $roll)->exists();
    }

    /** The unfinished signup for this email, or null if there is none or it expired. */
    private function openSignup(string $email): ?PendingSignup
    {
        $pending = PendingSignup::where('email', $email)->first();
        if ($pending === null || $pending->created_at->lt(EmailCodes::now()->subMinutes(EmailCodes::CODE_MINUTES))) {
            return null;
        }

        return $pending;
    }

    /**
     * New code -> $also (the signup rows) -> email, in one transaction: if the
     * email can't be sent, nothing is saved and the caller gets 503.
     */
    private function sendInTransaction(string $email, string $purpose, ?callable $also = null): void
    {
        try {
            DB::transaction(function () use ($email, $purpose, $also) {
                if ($also) {
                    $also();
                }
                $code = EmailCodes::issue($email, $purpose);
                [$subject, $why] = $purpose === 'signup'
                    ? ['Your NUML Timetable signup code', 'Use this code to finish creating your account']
                    : ['Your NUML Timetable password reset code', 'Use this code to set a new password'];
                $this->mail->send($email, $subject, "$why: $code\n\n"
                    .'It works for '.EmailCodes::CODE_MINUTES." minutes and only once.\n"
                    ."If you didn't ask for this, you can ignore this email.");
            });
        } catch (EmailException $e) {
            Log::error("$purpose code not sent to $email: ".$e->getMessage());
            throw new ApiException(503, self::CANT_SEND);
        }
    }

    /** {token, user}, like login. */
    private function loggedIn(User $user): JsonResponse
    {
        $token = Security::createAccessToken($user->id, $user->role, (int) $user->token_version);

        return response()->json(['token' => $token, 'user' => new UserResource($user)]);
    }
}

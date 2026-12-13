<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\EmailCode;
use Illuminate\Support\Carbon;

/**
 * 6-digit email codes for signup and forgot password (#93's services/email_codes.py).
 *
 * 6 digits, valid 10 minutes, single use, at most one new code a minute per
 * (email, purpose). 5 wrong tries (kept across new codes) lock the email for an
 * hour from the 5th one; no code is sent while it is locked. Only an HMAC of the
 * code is stored, keyed with the JWT secret, so someone reading the database
 * still can't use a code.
 */
final class EmailCodes
{
    public const CODE_LENGTH = 6;

    public const CODE_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    /** Wrong tries are remembered across new codes for this long (see issue()). */
    public const ATTEMPT_WINDOW_MINUTES = 60;

    /** How long the 5th wrong try locks the email, counted from that try. */
    public const LOCK_MINUTES = 60;

    public const WRONG_CODE = 'The code is wrong or has expired. Ask for a new one.';

    public const TOO_MANY = 'Too many attempts. Try again later.';

    public const WAIT_A_MINUTE = 'Please wait a minute before asking for a new code.';

    /** True if a code for this email and purpose went out less than a minute ago. */
    public static function sentRecently(string $email, string $purpose): bool
    {
        $row = self::row($email, $purpose);

        return $row !== null && $row->sent_at->gt(self::now()->subSeconds(self::RESEND_SECONDS));
    }

    /**
     * Creates (or replaces) the code for this email and purpose and returns it;
     * the caller emails it. Call it inside the caller's transaction: the row is
     * read FOR UPDATE, so a 5th wrong try landing at the same moment waits for
     * this write instead of having its count or lock overwritten (review of #128).
     *
     * While the email is locked it refuses (429) and nothing is sent: the code
     * couldn't be used anyway, and the lock must not be something anyone can
     * keep alive by asking for new codes for someone else's email (review of #128).
     * "Locked" includes 5 wrong tries whose lock check() is still writing.
     *
     * Wrong tries below 5 carry over to the new code while the last code is less
     * than ATTEMPT_WINDOW_MINUTES old. Otherwise asking for a new code (or starting
     * the signup again) would hand out 5 fresh guesses a minute, enough to work
     * through the million codes for someone else's email (review of #86).
     *
     * @throws ApiException 429 while locked
     */
    public static function issue(string $email, string $purpose): string
    {
        $now = self::now();
        $old = EmailCode::where('email', $email)->where('purpose', $purpose)->lockForUpdate()->first();
        if ($old !== null && self::isLocked($old, $now)) {
            throw new ApiException(429, self::TOO_MANY);
        }
        $lockOver = $old?->locked_until !== null;   // locked before, and the hour has passed
        $attempts = $old !== null && ! $lockOver && $old->sent_at->gt($now->copy()->subMinutes(self::ATTEMPT_WINDOW_MINUTES))
            ? (int) $old->attempts : 0;
        if ($attempts >= self::MAX_ATTEMPTS) {   // the 5th wrong try is setting its lock right now
            throw new ApiException(429, self::TOO_MANY);
        }

        $code = str_pad((string) random_int(0, 10 ** self::CODE_LENGTH - 1), self::CODE_LENGTH, '0', STR_PAD_LEFT);
        EmailCode::updateOrCreate(['email' => $email, 'purpose' => $purpose], [
            'code_hash' => self::hash($email, $purpose, $code),
            'expires_at' => $now->copy()->addMinutes(self::CODE_MINUTES),
            'attempts' => $attempts,
            'sent_at' => $now,
            'locked_until' => null,
        ]);

        return $code;
    }

    /**
     * Checks the code. On success it returns the row as it was checked; the
     * caller passes it to consume() in the same transaction as what the code
     * unlocks (single use).
     *
     * Every check first takes one try with a single conditional UPDATE
     * (attempts + 1 only while attempts < 5), so parallel requests can't get
     * more than 5 guesses between them; a right code gives its try back. This
     * runs outside any transaction, because a wrong guess fails the request and
     * a rollback would undo the count.
     *
     * @throws ApiException 400 wrong or expired, 429 too many tries
     */
    public static function check(string $email, string $purpose, string $code): EmailCode
    {
        $now = self::now();
        $row = self::row($email, $purpose);
        if ($row === null || $row->expires_at->lt($now)) {
            throw new ApiException(400, self::WRONG_CODE);
        }
        $tookATry = self::isLocked($row, $now) ? 0 : EmailCode::whereKey($row->id)
            ->where('attempts', '<', self::MAX_ATTEMPTS)->increment('attempts');
        if ($tookATry === 0) {
            self::lock($row->id, $now);   // heals a 5th try whose own lock() never ran
            throw new ApiException(429, self::TOO_MANY);
        }

        if (hash_equals($row->code_hash, self::hash($email, $purpose, trim($code)))) {
            // A right code costs nothing. > 0: a new code may have reset the count meanwhile.
            EmailCode::whereKey($row->id)->where('attempts', '>', 0)->decrement('attempts');

            // Not refresh(): a resend may have replaced the code since it was read, and
            // consume() must compare against the hash that was actually checked.
            return $row;
        }

        if ((int) EmailCode::whereKey($row->id)->value('attempts') < self::MAX_ATTEMPTS) {
            throw new ApiException(400, self::WRONG_CODE);
        }
        self::lock($row->id, $now);   // the 5th wrong try
        throw new ApiException(429, self::TOO_MANY);
    }

    /**
     * Uses up the code check() accepted. Call it inside the transaction that does
     * what the code unlocks. It deletes the row only if it still holds the code
     * that was checked: if a resend replaced it between check() and here (review
     * of #128), nothing is deleted, the new code stays usable, and this throws,
     * so the caller's transaction rolls back (no account, no new password).
     *
     * @throws ApiException 400 the code was replaced meanwhile
     */
    public static function consume(EmailCode $checked): void
    {
        $deleted = EmailCode::whereKey($checked->id)->where('code_hash', $checked->code_hash)->delete();
        if ($deleted !== 1) {
            throw new ApiException(400, self::WRONG_CODE);
        }
    }

    /**
     * Starts the hour's lock on a row with 5 wrong tries, unless it has one. Safe
     * to repeat: whereNull lets only the first caller set it. check() also runs it
     * whenever it finds 5 tries and no lock, so a request that died between its
     * count and its lock (review of #128) can't leave the email refusing codes
     * with no lock that ever ends. (issue() can't heal it: it runs inside the
     * caller's transaction, which its 429 rolls back. It stops refusing anyway
     * once the last code is ATTEMPT_WINDOW_MINUTES old.)
     */
    private static function lock(int $id, Carbon $now): void
    {
        EmailCode::whereKey($id)->whereNull('locked_until')->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->update(['locked_until' => $now->copy()->addMinutes(self::LOCK_MINUTES)]);
    }

    /** True while an email's 5 wrong tries keep it locked. */
    private static function isLocked(EmailCode $row, Carbon $now): bool
    {
        return $row->locked_until !== null && $row->locked_until->gt($now);
    }

    /** UTC, like the naive DATETIMEs Python writes. */
    public static function now(): Carbon
    {
        return Carbon::now('UTC');
    }

    private static function row(string $email, string $purpose): ?EmailCode
    {
        return EmailCode::where('email', $email)->where('purpose', $purpose)->first();
    }

    private static function hash(string $email, string $purpose, string $code): string
    {
        return hash_hmac('sha256', "$email:$purpose:$code", (string) config('timetable.jwt.secret'));
    }
}

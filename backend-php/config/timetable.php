<?php

/*
|--------------------------------------------------------------------------
| Timetable settings (the PHP twin of backend/app/config.py)
|--------------------------------------------------------------------------
|
| Every setting the API needs, read from the environment with the SAME names
| as the Python backend, so Render keeps the same variables after cutover.
| Code reads them with config('timetable.jwt.secret') etc., never env().
|
| Database settings are not here: Laravel reads DB_URL / DB_SSL_CA in
| config/database.php.
*/

return [

    // --- Auth / JWT --------------------------------------------------------
    'jwt' => [
        // Required, no default: anyone who knows it can forge a token for any
        // user. AppServiceProvider refuses to serve requests without it.
        // At least 32 characters (Security::MIN_SECRET_BYTES). Always HS256:
        // the algorithm is fixed in Security, not read from JWT_ALGORITHM.
        'secret' => env('JWT_SECRET_KEY'),
        'expire_minutes' => (int) env('ACCESS_TOKEN_EXPIRE_MINUTES', 60),
    ],

    // --- API docs ------------------------------------------------------------
    // /docs and /openapi.json. Public, like FastAPI's: admins create staff
    // accounts there (there's no admin screen for it yet), so on by default,
    // production included. Fails closed: only true/1/yes/on turn it on; a
    // typo or "off"/"no" hides it. ((bool) "off" would have been true.)
    'docs_enabled' => filter_var(env('DOCS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    // --- Email (signup and forgot-password codes, from #93) -----------------
    // "console": write the code to the log instead of sending it (local, CI).
    // "brevo":   send through Brevo's HTTPS API (Render blocks outgoing SMTP).
    // The password of every demo account (php artisan demo:seed / db:seed). 8+ characters.
    // Never written in the code: the deploy is public, so it would open the admin account.
    'seed_password' => env('SEED_PASSWORD'),

    'email' => [
        'provider' => env('EMAIL_PROVIDER', 'console'),
        'brevo_api_key' => env('BREVO_API_KEY'),
        'from' => env('EMAIL_FROM'),
        'from_name' => env('EMAIL_FROM_NAME', 'NUML Timetable'),
    ],

    // --- Signup: which NUML emails make which role (decided 28 Nov) ----------
    // The email is the only proof of who someone is, so it alone decides the role.
    // Emails are lowercased before matching. A new campus or student email
    // format needs only one new line in student_patterns; the named group
    // "sysid" becomes the student's sys_id.
    'signup' => [
        'student_patterns' => [
            // numl-f24-26789@numls.edu.pk
            '/^numl-[a-z]\d{2}-(?<sysid>\d+)@numls\.edu\.pk$/D',
            // NUML-ISB-F25-23367@numlit.edu.pk (campus code, then the term)
            '/^numl-[a-z]{2,5}-[a-z]\d{2}-(?<sysid>\d+)@numlit\.edu\.pk$/D',
        ],
        // Student-only domains: an address here that fits no pattern is refused (400),
        // never made a teacher.
        'student_domains' => ['numls.edu.pk', 'numlit.edu.pk'],
        // Domains whose emails sign up as a teacher (decided 3 Dec: teachers use their
        // NUML email and are teachers at once, no approval step; the Timetable's
        // signup page). A coordinator or admin then links them to their teacher
        // record, unless the coordinator's teachers list already has that email.
        // SIGNUP_STAFF_DOMAINS= (empty) on Render closes teacher signup again.
        // Careful: env() returns '' for a variable that is SET but empty and then
        // ignores the default below, so for the numl.edu.pk default the variable
        // must not exist on Render at all (delete it; don't just clear its value).
        'staff_domains' => array_values(array_filter(array_map('trim',
            explode(',', strtolower((string) env('SIGNUP_STAFF_DOMAINS', 'numl.edu.pk')))))),

        // signup, verify-email, resend-code, forgot-password and reset-password
        // share this many requests a minute per client address (throttle:email-codes).
        // Campus Wi-Fi puts many students behind one address, and one signup is
        // 3 or 4 requests (signup, verify, often a resend), so 120 lets about 30
        // students a minute through. Per email there are tighter limits anyway
        // (one code a minute, 5 wrong tries an hour).
        // Anything but a whole number above 0 falls back to 120 (review of #128):
        // set but empty, 0 or junk would be (int) 0, a limit that refuses every
        // signup, and a negative number would have become a limit of 1 a minute.
        'per_address_per_minute' => (fn (int $n) => $n > 0 ? $n : 120)((int) env('SIGNUP_PER_ADDRESS_PER_MINUTE')),
    ],

    // --- File uploads (exam papers, lecture materials) ----------------------
    // disk: a disk from config/filesystems.php. "local" = storage/app/private,
    // which is NOT kept across a Render redeploy; on Render use "s3" (Supabase
    // Storage, DEPLOY.md). php artisan uploads:check tests the disk.
    // max_mb: keep it at or below the Dockerfile's upload_max_filesize (25M),
    // or PHP drops bigger files before the app can answer 413.
    'uploads' => [
        'disk' => env('UPLOAD_DISK', 'local'),
        'max_mb' => (int) env('MAX_UPLOAD_MB', 20),
    ],

];

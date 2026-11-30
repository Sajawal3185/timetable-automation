# Frontend browser tests

These scripts open the real pages from `frontend/` in jsdom, a browser that runs
in Node, and click through them against a local PHP backend. They live outside
`frontend/`, so Netlify never publishes them.

| Script | What it covers |
|---|---|
| `signup.mjs` | Signup (student and teacher, from either side), the email rules, wrong code, an email or roll number that already has an account, resend and "Change details", 5 wrong codes closing the form (signup and forgot password), logged in on both sides, forgot password, the hidden username field, mock-mode notice, and `tt-api.js` edge cases (429 wording and Retry-After, HTML or Laravel-shaped answers, a timeout, no stale token on public calls) |
| `archive.mjs` | Past papers and lectures: a student upload, the review page (approve, reject with a reason, fix the instructor name), file types, "My uploads", and a teacher who just signed up (not linked yet: review note, Timetable message) |

## Run them

Use a **fresh** scratch database each time: the scripts expect the demo seed and
nothing else. Never point this at staging.

1. Start the backend in Git Bash, from `backend-php/`:

   ```bash
   export DB_URL= DB_SSL_CA= DB_CONNECTION=sqlite DB_DATABASE=/tmp/fe-test.sqlite \
          UPLOAD_DISK=local EMAIL_PROVIDER=console LOG_CHANNEL=single SEED_PASSWORD=frontend-test-1
   rm -f /tmp/fe-test.sqlite && touch /tmp/fe-test.sqlite
   php artisan migrate --seed --force
   php artisan serve --port=8124
   ```

   **On Windows**, `artisan serve` starts its PHP server without the `TEMP`
   variable, so every upload fails ("unable to create a temporary file") and
   the upload checks in `archive.mjs` fail with it. Start PHP's server
   directly instead, which keeps `TEMP`:

   ```bash
   cd public && php -S 127.0.0.1:8124 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
   ```

   Run it from the same shell, so the variables exported above reach it
   (`artisan serve` drops most of them too).

   `EMAIL_PROVIDER=console` writes every email to `storage/logs/laravel.log`
   instead of sending it; `signup.mjs` reads the 6-digit codes from there.

2. In a second terminal, from `frontend-tests/`:

   ```bash
   npm install
   npm test            # or: npm run signup / npm run archive
   ```

Each script prints `ok` or `FAIL` per check and ends with `ALL PASSED` or
`N FAILED` (exit code 1).

Settings, if yours differ: `API` (backend address, default
`http://127.0.0.1:8124`), `LARAVEL_LOG`, `SEED_PASSWORD`.

"Not implemented: navigation" is hidden on purpose: jsdom can't follow links or
`location.replace()`, so the scripts check what a page saved or showed instead.

# Frontend browser tests

These scripts open the real pages from `frontend/` in jsdom, a browser that runs
in Node, and click through them against a local PHP backend. They live outside
`frontend/`, so Netlify never publishes them. (The harness, `lib.mjs`, comes
from #86.)

| Script | What it covers |
|---|---|
| `archive-auth.mjs` | The Archive's student login (NUML email only: a roll number or ID is refused in the page; teachers and admins turned away, token thrown away), the admin login (students and HODs turned away; no signup link, a forgot link for admins), which login page a logged-out visitor gets, student-only signup (in the page and on the server), a taken roll number, wrong code, 5 wrong codes closing the form, forgot password, HOD 403 on the review queue, mock-mode notice |

## Run them

Use a **fresh** scratch database each time: the scripts expect the demo seed,
one admin with a personal email, and nothing else. Never point this at staging.
Inside a script the numbered sections run in order and build on each other (in
`archive-auth.mjs`, section 6 uses the account section 4 made, and 6b changes the
admin password that section 7 logs in with), so run a script whole, never one section.

1. Start the backend in Git Bash, from `backend-php/`:

   ```bash
   export DB_URL= DB_SSL_CA= DB_CONNECTION=sqlite DB_DATABASE=/tmp/fe-test.sqlite \
          UPLOAD_DISK=local EMAIL_PROVIDER=console LOG_CHANNEL=single SEED_PASSWORD=frontend-test-1
   rm -f /tmp/fe-test.sqlite && touch /tmp/fe-test.sqlite
   : > storage/logs/laravel.log   # empty the log: the scripts read codes from it
   php artisan migrate --seed --force
   php artisan admin:create test.admin@gmail.com "Test Admin"   # password: frontend-test-1
   php artisan serve --port=8124
   ```

   **On Windows**, `artisan serve` starts its PHP server without the `TEMP`
   variable, so uploads fail ("unable to create a temporary file"). Start PHP's
   server directly instead, which keeps `TEMP`:

   ```bash
   cd public && php -S 127.0.0.1:8124 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
   ```

   Run it from the same shell, so the variables exported above reach it
   (`artisan serve` drops most of them too).

   `EMAIL_PROVIDER=console` writes every email to `storage/logs/laravel.log`
   instead of sending it; the scripts read the 6-digit codes from there.

2. In a second terminal, from `frontend-tests/`:

   ```bash
   npm install
   npm test
   ```

Each script prints `ok` or `FAIL` per check and ends with `ALL PASSED` or
`N FAILED` (exit code 1).

Settings, if yours differ: `API` (backend address, default
`http://127.0.0.1:8124`), `LARAVEL_LOG`, `SEED_PASSWORD`, `ADMIN_EMAIL`
(default `test.admin@gmail.com`).

"Not implemented: navigation" is hidden on purpose: jsdom can't follow links or
`location.replace()`, so the scripts check what a page saved or showed instead.

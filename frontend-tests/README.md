# Frontend browser tests

These scripts open the real pages from `frontend/` in jsdom, a browser that runs
in Node, and click through them against a local PHP backend. They live outside
`frontend/`, so Netlify never publishes them.

| Script | What it covers |
|---|---|
| `signup.mjs` | Signup (student and teacher), the email rules, wrong code, one account per roll number, logged in on both sides, forgot password, mock-mode notice |
| `archive.mjs` | Past papers and lectures: a student upload, the review page (approve, reject with a reason, fix the instructor name), file types, "My uploads" |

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

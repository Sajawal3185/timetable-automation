# Frontend: NUML Archive + Timetable Automation

Plain HTML, CSS and JavaScript. No build step.

```bash
cd frontend
python -m http.server 8000
```

Open <http://localhost:8000/html/index.html>. Use `localhost`, not a LAN IP:
mock login hashes passwords with `crypto.subtle`, which browsers only allow on
`https://` or `localhost`.

## Two systems, two sessions

| | NUML Archive | Timetable Automation |
|---|---|---|
| Pages | `html/*.html` | `html/timetable/*.html` |
| Scripts | `js/common.js` + page scripts | `js/timetable/*.js` (never loads `common.js`) |
| Login | NUML email or ID (`identifier`) + password | NUML email or ID (`identifier`) + password |
| Browser storage | `numlToken` + `numlUser` | `ttAuthToken` (the JWT only, no profile) |

The landing page (`index.html`) and the Archive dashboard each have one link to
`html/timetable/timetable-login.html`.

### Signup and forgot password (shared by both)

`html/timetable/signup.html` and `html/timetable/forgot-password.html` serve both
sides; one account works for both. The Archive's login page links to them with
`?from=archive`, which only changes where "Back to login" goes and where you land
after signup (signup logs you in on **both** sides). The old
`html/forgot-password.html` forwards to the shared page.

- The email decides the account (backend `config/timetable.php` "signup"):
  `numl-f24-26789@numls.edu.pk` and `numl-isb-f25-23367@numlit.edu.pk` are
  students, `name@numl.edu.pk` is a teacher. The page only picks the form; the
  backend decides the role.
- A 6-digit code is emailed (10 minutes, one use). Both pages need the real
  backend: in mock mode they say so and keep their forms closed.
- An account with no email (made by an admin, the demo accounts) gets no reset
  code; the page tells the person to ask their department admin, who can set a
  new password (`PUT /api/admin/users/{id}` `{password}`, backend #128).
- Browser tests for these pages and the archive pages: `frontend-tests/` (outside
  `frontend/`, so Netlify doesn't publish them).

## Timetable pages and who may open them

| Page | student | teacher | hod | admin |
|---|:-:|:-:|:-:|:-:|
| `timetable-login.html`, `signup.html`, `forgot-password.html` | public | public | public | public |
| `timetable.html` (week, Mon to Sun) | start | start | yes | no |
| `swaps.html` (request a swap) | no | yes | no (API is teacher-only) | no |
| `swap-approvals.html` (approve/reject) | no | no | start | yes |
| `makeup.html` (find slots, book) | no | yes | yes | no |
| `admin.html` (link to backend `/docs`) | no | no | no | start |

Every page calls `TT.init({ allowed: [...] })` (`js/timetable/tt-layout.js`):
no token goes to the login, `GET /api/auth/me` decides the role, and a role that
is not allowed gets a refusal card without the page's data ever being loaded.
This only decides what is shown. The backend's 403 is what protects data.

## Mock mode vs real backend

One switch: `API_BASE` in `js/timetable/tt-config.js` (and the Archive's own in `js/api.js`). Both point at the deployed backend; set them to `""` for mock mode.

- `""` (default): **mock mode**. `js/timetable/tt-mock.js` answers requests
  from `mock/db/*.json`.
- `"http://localhost:8000"` (or the deployed URL): every request goes to the
  FastAPI backend with `Authorization: Bearer <token>`. CORS must allow the
  frontend's origin.

### Mock mode is a stand-in, not security

It runs in the browser, so anyone can change it. It exists so the UI can be
built and demoed before the backend runs. It still behaves like the API:

- Passwords are checked against `mock/db/users.json` (SHA-256 of
  `identifier:password`). A wrong password returns **401** and shows an error.
- Tokens are random and only valid in the mock's session table. A value typed
  into `localStorage` by hand gets a 401 and the user is sent to the login.
- Role checks, status codes and error texts are copied from
  `backend/app/routers/`. Responses are cut down to the Pydantic schema fields.
- Changes (swaps, approvals, bookings, read notifications) are kept in
  `sessionStorage` for the current tab. Close the tab to reset the demo.

### Demo accounts (mock mode only)

| Role | Roll number / Staff ID | Password | Notes |
|---|---|---|---|
| student | `Se-9244330` | `student123` | section #1 (BSSE-5A) |
| student | `cs-9255101` | `student123` | section #3, CS department |
| teacher | `tr-100201` | `teacher123` | SE department, teacher #1 |
| teacher | `tr-200401` | `teacher123` | CS department, teacher #4 |
| hod | `hod-100301` | `hodpass123` | SE department, also teacher #2 |
| admin | `adm-100001` | `adminpass1` | |

Try: as `tr-100201`, swap *Mon 08:30 SE-311* with *Mon 10:00 SE-312* (409:
teacher clash), then *Wed 10:00 SE-311* with *Wed 08:30 SE-315* (pending). Log
in as `hod-100301` and approve it; the teacher's week changes and the bell
shows "approved".

## Backend gaps the frontend works around

Found while reading `backend/app/` (8 Nov 2026). The frontend follows the code,
not the docs, and these need backend changes before real mode works:

1. **`/api/auth/me` returns only `{id, name, role}`.** The timetable page needs
   the student's `section_id` and the teacher's `teacher_id` (and swaps use
   `department_id`). Mock mode adds these three fields; in real mode the pages
   show "your account is not linked" until `UserOut` includes them.
2. **The backend cannot start yet:** `app/main.py` is empty, `app/config.py`,
   `app/dependencies.py` and the top-level `database` module do not exist,
   and `get_current_user` is not defined anywhere.
3. `User` has `email` but no `identifier` column, while `routers/auth.py`
   queries `User.identifier`.
4. `swap_service.py` and `conflict_checker.py` use `entry.day`; the model
   column is `day_of_week`. `conflict_checker` reads
   `scheduler_rules.HARD_CONFLICT_TYPES`, which does not exist.
5. FastAPI has no `/api/sections` or `/api/teachers` endpoint, so there sections
   and teachers are shown as `Section #id` / `Teacher #id`. The PHP backend has
   both (and mock mode answers them), so names are shown.
6. `POST /api/swap-requests` is teacher-only, so an HOD cannot request a swap.
7. A swap exchanges the times of two existing classes; there is no "move to a
   new day/time/room" request.
8. Swap notifications go to both teachers and both sections' students, not to
   the HOD who must approve. Booking a makeup sends no notification
   (`recipients_for_makeup` is never called).
9. The makeup solver sorts rooms by capacity then name, so a lab can be the
   "recommended" room for a lecture course.

# How the system works

A plain-language map of the whole system: what it holds, who does what, and how
each workflow runs from start to finish. For exact request and response shapes
see [`api-contract.md`](api-contract.md); this file explains the logic behind
them. Written 14 Dec 2026 from the PHP backend (`backend-php/`) on `main`.

---

## 1. The big picture

There are **two websites on one backend and one database**:

| | Timetable Automation | NUML Archive |
|---|---|---|
| Who uses it | staff (teachers, HODs, coordinators) and students | students and admins |
| What it does | each person's weekly timetable, class swaps, makeup classes, empty rooms, events, notifications | past papers, lecture materials, GPA calculator, software list |
| Frontend | `frontend/html/timetable/*.html` | `frontend/html/*.html` |

Because there is one database, a change in the Timetable (a swap, a makeup, an
edited class) shows in a student's "My Timetable" on the Archive at once.

Every request carries a login token (JWT, 60 minutes, no refresh). **The role
is always read from the database, never from the request**, so a user cannot
claim a role they don't have. The frontend hides pages by role for comfort;
the backend's `403` is what actually protects data.

---

## 2. What the system stores

```
Department ─┬─ Section ── (students belong to one section)
            ├─ Course
            ├─ Teacher record ── (linked to at most one user account)
            ├─ Room  (or a shared room: department = none)
            └─ users: one HOD, one coordinator, many teachers

TimetableEntry = Section + Course + Teacher + Room + day + start/end (+ group label)
MakeupClass    = the same, plus an optional date and a reason
SwapRequest    = "exchange the times of class A and class B", pending → approved / rejected / cancelled
Notification   = a message to one user
Event          = calendar item: a department's, or university-wide
Archive        = ExamPaper, LectureMaterial (pending → approved / rejected), GradeRecord, SoftwareResource
```

Two ideas to keep apart:

- **A user account** is someone who can log in (`users` table). Its
  `department_id` decides **what they may manage**.
- **A teacher record** is a name on the timetable (`teachers` table). Its
  `department_id` decides **where they appear**. An account and a record are
  joined by `teacher_id`; until they are linked, a teacher who logs in sees no
  classes of their own.

---

## 3. The five roles

| Role | Who | Scope | How someone gets it |
|---|---|---|---|
| **admin** | the project team | every department, and the whole Archive | only `php artisan admin:create` on the server; never through the API |
| **coordinator** | one per department | that department's Timetable | a teacher promoted by an admin, or handed over by the current coordinator |
| **hod** | one per department | that department's Timetable (less than a coordinator) | a teacher promoted by an admin or by the department's coordinator |
| **teacher** | anyone with a `@numl.edu.pk` email | their own classes | self-signup with the NUML staff email |
| **student** | anyone with a student NUML email | their own section, and the Archive | self-signup (or activating a roster account) |

"One per department" is enforced twice: `RoleChange::checkLead()` gives a
readable `409`, and a unique index on `(role, lead_department_id)` stops two
requests that arrive at the same moment.

### 3.1 Admin — runs everything

- Creates other staff accounts directly (`POST /api/auth/users`) and makes any
  teacher a HOD or coordinator of any department.
- Changes any user: role, department, section, linked teacher record, roll
  number; sets a password for an account with no email (it can't use "forgot
  password").
- Everything a coordinator can do, in **every** department, plus the **shared**
  rooms and **university-wide** events.
- **The only reviewer of the Archive:** approves or rejects student uploads,
  keeps the software list.
- Admin passwords must be 12+ characters (everyone else 8+).

### 3.2 Coordinator — runs one department's Timetable

Everything below applies **only to their own department** (`Roles::managesDepartment()`).

- **People:** sees the department's teachers, HOD and coordinator on the users
  screen. May change only `role` and `teacher_id`:
  - makes a teacher the HOD, or the HOD back to teacher;
  - links a teacher's account to their teacher record;
  - **hands over** the coordinator role: the person they promote becomes
    coordinator and they become a teacher in the same step (it can't be undone
    by them, only by an admin).
- **Data:** uploads the department's timetable (`POST /api/timetable/import`,
  optionally replacing the old one) and its lists of teachers, courses,
  sections and rooms; adds, edits and deletes single classes; creates and edits
  the department's rooms; sets each section's student count.
- **Daily work:** approves or rejects swap requests from the department's
  teachers; books makeup classes for any teacher of the department; manages the
  department's events.
- **No Archive access at all.**

### 3.3 HOD — the department's academic head

Same department-only scope as the coordinator, **except people**:

- Timetable import, department lists, single-class edits, rooms, section
  student counts, events: **yes**.
- Approves or rejects swap requests: **yes**.
- Books makeup classes for any teacher of the department: **yes**.
- Users screen, roles, linking accounts: **no**, that is the coordinator's job.
- Cannot request a swap themselves (see the gaps, section 7).
- No Archive access.

### 3.4 Teacher — their own classes

- Sees the timetable (their own week once their account is linked to their
  teacher record).
- **Requests a swap** of one of their own classes with another class; may cancel
  it while it is pending.
- **Finds and books a makeup class** for their own teacher record only.
- Searches empty rooms, reads events and their notifications.
- No Archive access.

### 3.5 Student — their own section, and the Archive

- **Timetable:** sees only their own section's classes and makeups (asking for
  another section is a `403`). They can change their section themselves
  (`PUT /api/auth/me/section`).
- **Archive:** browses and downloads past papers and lecture materials, uploads
  their own (they wait for an admin's review), uses the GPA calculator and saves
  their own grades, reads the software list.
- Reads events, searches empty rooms, gets notifications about their section.

### 3.6 Who may do what

| Action | student | teacher | hod | coordinator | admin |
|---|:-:|:-:|:-:|:-:|:-:|
| See timetable | own section | yes | yes | yes | yes |
| Request / cancel a swap | | own classes | | | |
| Approve / reject a swap | | | own dept | own dept | all |
| Find slots / book a makeup | | for self | own dept | own dept | all |
| Edit one class, import timetable | | | own dept | own dept | all |
| Import teachers / courses / sections / rooms | | | own dept | own dept | all |
| Create / edit rooms | | | own dept | own dept | all + shared |
| Set a section's student count | | | own dept | own dept | all |
| Create / edit events | | | own dept | own dept | all + university-wide |
| Users screen: change role, link teacher | | | | own dept staff | all |
| Users screen: department, section, password, roll no. | | | | | yes |
| Create staff accounts | | | | | yes |
| Archive: browse, download, upload | yes | | | | yes |
| Archive: approve / reject uploads, software list | | | | | yes |
| GPA calculator | yes | | | | yes |
| Empty rooms, events, notifications (read) | yes | yes | yes | yes | yes |

---

## 4. How each workflow runs

### 4.1 Accounts

**Teacher signup**
1. Enters a `name@numl.edu.pk` email, name, password and **chooses a department**.
2. Gets a 6-digit code by email (10 minutes, one use; 5 wrong tries lock the
   email for an hour).
3. Types it back: the account is created as `teacher` in that department.
4. If the department's teachers list already has that email, the account links
   to its teacher record automatically. Otherwise the coordinator (or an admin)
   links it on the users screen.

**Student signup:** the same, with a student email (`numl-f24-26789@numls.edu.pk`),
a section and a roll number. Students on an old roster activate instead by
setting a password (`/api/auth/activate`).

**The email decides the role.** Signup never creates anything above teacher.
HODs and coordinators are always promoted teachers; admins are only made on the
server.

### 4.2 Setting up a department (coordinator or HOD)

1. **Upload the timetable** (Excel, CSV or a PDF saved from Excel/Word).
   - Always a **dry run first**: the answer shows what was read, the problems
     row by row, and what *would* be created. Nothing is saved.
   - Then save. Every section, course, teacher and room named in the file is
     found by name or **created**, and the classes are added. Re-uploading the
     same file adds nothing twice.
   - `replace=true` removes the department's old classes (and the swap requests
     about them) first, in the same transaction.
2. **Fill in what a timetable doesn't contain**, by uploading the department's
   lists or editing by hand:
   - teachers' **emails** (so accounts link themselves),
   - courses' **credit hours** and whether they are **labs**,
   - sections' **student counts**,
   - rooms' **capacity**, **type** (lecture/lab) and **building**.
   Without student counts and room capacities, the makeup finder can't pick a
   room and says what is missing.
3. **Link accounts**: on the users screen, join each teacher's account to their
   teacher record (if the email didn't already).
4. **Name the HOD** (coordinator or admin).

### 4.3 Swapping two classes

A swap **exchanges the day and time** of two classes. Each class keeps its own
teacher, section and room.

1. A **teacher** picks one of their own classes and the class to swap with, with
   an optional reason.
2. The system checks the new times against everything else:
   - **hard clash** (a teacher, section or room in two places at once): refused
     with `409`, listing the clashes;
   - **soft problems** (e.g. a long gap in the students' day): allowed, returned
     as warnings.
   - Also refused: the same class twice, two classes of the same course for the
     same section, or a swap already pending for these classes.
3. The request is saved as **pending**. Both teachers and the students of both
   sections get a `swap_requested` notification.
4. The **HOD or coordinator of the requester's department** (or an admin)
   approves or rejects it. Nobody decides their own request. A rejection needs
   a note.
5. On **approve**, the clash check runs again under a database lock (something
   may have changed since the request), the two classes exchange times, and
   everyone involved gets `swap_approved`. On reject, `swap_rejected`.
6. While pending, the requester may **cancel** it.

### 4.4 Makeup classes

1. A teacher (for themselves), or the HOD / coordinator (for any teacher of the
   department), or an admin, asks for free slots: section, teacher, course,
   length (30–240 minutes, default 60), optionally a preferred room and days.
2. The **solver** returns every start time where the teacher and the section are
   both free, with rooms that fit:
   - times follow the **section's shift** (morning sections get morning
     periods, evening sections evening ones), read from the timetable;
   - a room must be **big enough** for the section, of the **right type** (labs
     for lab courses, never a lab for a lecture course) and belong to the
     section's department or be shared;
   - the preferred room comes first if free, then the smallest that fits;
   - a slot that leaves students a long gap is still offered, with a warning.
3. The person books one slot (optionally for a specific date). It is checked
   again at booking time; if someone else just took the room, `409`.
4. The teacher and the section's students get `makeup_added`.

### 4.5 Changing one class by hand

On the department's timetable, a HOD, coordinator or admin adds, moves or
deletes a single class. Every save is checked against all classes and makeups
(two lab groups of one section at once is allowed). The class's teacher (before
and after the change) and the section's students get `schedule_changed`.

### 4.6 Empty rooms

Anyone logged in can ask "which rooms are free on Wednesday 10:00–11:00?"
(optionally for a date, a minimum capacity and a department). A room is free
when no class and no scheduled makeup overlaps that time. Smallest rooms first.

### 4.7 Events

HODs and coordinators manage their department's events (deadlines, holidays,
department events); admins also manage university-wide ones. Everyone reads
them by month or date range.

### 4.8 The Archive: uploads and review

1. A **student** uploads a past paper or lecture material. Its real content is
   checked against its extension (a renamed file is refused). It starts as
   **pending** and is hidden from everyone except the uploader and the admins.
2. The admins get `upload_pending`.
3. An **admin** approves it (it becomes public; they may correct the instructor
   name) or rejects it with an optional note. The student is notified.
4. An admin's own upload is public at once. Once approved, an item can only be
   deleted, not "un-approved".

### 4.9 GPA calculator

Students (and admins) calculate GPA and CGPA on NUML's grade scale (Fall 2021
onwards), optionally adding a previous CGPA, and choose how repeated courses
count (all, latest, best). They can save their grades by term and get a summary.

### 4.10 Notifications

| Type | Sent to | When |
|---|---|---|
| `swap_requested` | both teachers, both sections' students | a swap is requested |
| `swap_approved` / `swap_rejected` | the same people | it is decided |
| `makeup_added` | the teacher, the section's students | a makeup is booked |
| `schedule_changed` | the class's teachers (old and new), the section's students | a class is added, moved or removed by hand |
| `upload_pending` | admins | a student uploads to the Archive |
| `upload_approved` / `upload_rejected` | the uploader | an admin decides |

A teacher record with no linked account gets nothing: there is nobody to send to.

---

## 5. Scheduling rules

| Rule | Level | Where |
|---|---|---|
| A teacher can't be in two places at overlapping times | hard | `SchedulerRules`, `ConflictChecker` |
| A room can't hold two classes at overlapping times | hard | same |
| A section can't have two classes at overlapping times | hard | same |
| Exceptions: the same class itself; parallel electives of one section; different lab groups (Group A / B) | not a clash | same |
| A room must fit the section's student count, and its capacity must be known | hard (makeups) | `MakeupSolver`, booking |
| Lab course → lab room; lecture course → not a lab | hard (makeups) | same |
| A section uses its own department's rooms or shared ones | hard (makeups) | same |
| A student's day shouldn't have a gap over 2 hours | soft (warning) | `SchedulerRules::softSectionGaps` |

Hard rules refuse the change. Soft rules allow it and warn.

---

## 6. Safety rules built into the code

- **Department scope:** every HOD/coordinator action goes through
  `Roles::managesDepartment()`. Another department's data is `403`; another
  department's user on the users screen is `404` (they shouldn't even know it
  exists).
- **Nobody changes their own role** (except a coordinator handing over, which
  makes them a teacher).
- **Students and admins never change role through the API.**
- **Race conditions:** swaps, approvals, bookings and role changes lock the rows
  they read, so two people acting at the same moment can't both win.
- **Everything or nothing:** an import, a swap decision or a role change that
  fails half-way saves nothing, including its notifications.
- **Rate limits:** logins, signup codes, uploads and imports are limited per
  account and per address.

---

## 7. Known gaps (found while writing this, 14 Dec)

These are places where the code, the frontend or the design is weaker than the
rest. Each is a candidate issue.

1. **Coordinators can't open any Timetable page.** The frontend's role lists
   (`TT.init({ allowed: [...] })` in `frontend/js/timetable/*.js`) never include
   `coordinator`: `timetable.html` allows student/teacher/hod, `swap-approvals.html`
   hod/admin, `makeup.html` teacher/hod, `admin.html` admin. A coordinator who logs
   in gets a refusal card on every page. Admins also can't open the week view.
2. **No frontend for the department and people tools.** There are no screens for
   the users screen, timetable import, department lists, rooms, section student
   counts, single-class edits or events. `admin.html` only points at the API docs.
   Today these are reachable only with Postman or curl.
3. **The people who approve swaps aren't told about them.** `swap_requested`
   goes to the two teachers and the students (`Notifier::recipientsForSwap`), not
   to the HOD or coordinator who must decide. Students are told about a swap that
   may never happen.
4. **The other teacher in a swap isn't asked.** A swap moves another teacher's
   class with only the HOD's approval; that teacher is notified but can't
   accept or refuse.
5. **HODs and coordinators who teach can't request a swap.** `POST
   /api/swap-requests` is `role:teacher` only.
6. **The department chosen at signup is never checked.** Anyone with a
   `@numl.edu.pk` email can pick any department and then appear on that
   department's users screen, where they can be made HOD or handed the
   coordinator role.
7. **Two department fields can disagree.** `users.department_id` (what you may
   manage) and `teachers.department_id` (where you appear) are set separately and
   nothing keeps them equal after linking.
8. **Name matching can create duplicates.** The timetable and the lists match
   teachers, sections and rooms by name. "Dr. Ali" and "Dr. Ali Khan" become two
   records; the email then links to the one with no classes.
9. **`frontend/README.md` is out of date:** its page and role table has no
   coordinator column, and its demo accounts have no coordinator.
10. **No frontend tests.** The backend has about 50 PHPUnit test files run by CI;
    the frontend has none.

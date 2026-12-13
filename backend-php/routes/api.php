<?php

/*
| Every endpoint of the API. Laravel adds the /api prefix to everything here.
|
| One group per Python router, in alphabetical order (like backend/app/main.py),
| so two PRs adding routes don't touch the same lines. See CONVENTIONS.md.
|
|   Route::get('/rooms', [RoomController::class, 'index'])->middleware('jwt');            // any logged-in user
|   Route::post('/rooms', [RoomController::class, 'store'])->middleware('role:hod,admin'); // these roles only
*/

use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DepartmentDataController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\ExamPaperController;
use App\Http\Controllers\Api\GpaController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\LectureMaterialController;
use App\Http\Controllers\Api\MakeupController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\SignupController;
use App\Http\Controllers\Api\SoftwareResourceController;
use App\Http\Controllers\Api\SwapController;
use App\Http\Controllers\Api\TimetableController;
use App\Http\Controllers\Api\TimetableEntryController;
use App\Services\DepartmentImport;
use App\Support\Roles;
use Illuminate\Support\Facades\Route;

// --- GPA / CGPA (routers/gpa.py): the Archive's (students, admins), own records only
Route::middleware('role:'.Roles::list(Roles::ARCHIVE))->prefix('gpa')->group(function () {
    Route::get('grade-scale', [GpaController::class, 'gradeScale']);
    Route::post('calculate', [GpaController::class, 'calculate']);
    Route::get('records', [GpaController::class, 'records']);
    Route::post('records', [GpaController::class, 'addRecord']);
    Route::delete('records/{recordId}', [GpaController::class, 'deleteRecord'])->whereNumber('recordId');
    Route::get('summary', [GpaController::class, 'summary']);
});

// --- admin: the users screen (new in PHP, not in FastAPI) ---------------------
// Admins; coordinators for their own department's staff (RoleChange).
Route::prefix('admin')->controller(AdminUserController::class)->middleware('role:'.Roles::ADMIN.','.Roles::COORDINATOR)->group(function () {
    Route::get('/users', 'index');
    Route::put('/users/{userId}', 'update')->whereNumber('userId');
});

// --- auth (routers/auth.py) ---------------------------------------------------
Route::prefix('auth')->controller(AuthController::class)->group(function () {
    // throttle:auth (AppServiceProvider), over any limit = 429 + Retry-After:
    //   10 a minute per account per address
    //   30 a minute per account, from any address
    //  100 a minute per address, any accounts
    // login and activate share ONE budget: 6 logins + 4 activations for the
    // same account count as 10.
    Route::post('/login', 'login')->middleware('throttle:auth');
    Route::post('/activate', 'activate')->middleware('throttle:auth');
    Route::get('/me', 'me')->middleware('jwt');
    Route::post('/users', 'createUser')->middleware('role:admin');
    // A student picks another section (their timetable is their section's week).
    Route::put('/me/section', 'setSection')->middleware('role:'.Roles::STUDENT);
});

// --- department lists from a file (new in PHP) --------------------------------
// The department's HOD or coordinator, or an admin (checked in the controller).
Route::post('/departments/{departmentId}/import/{kind}', [DepartmentDataController::class, 'import'])
    ->whereNumber('departmentId')->whereIn('kind', DepartmentImport::KINDS)
    ->middleware(['role:'.Roles::list(Roles::ADMINS), 'throttle:imports']);

// --- events (routers/events.py) -----------------------------------------------
Route::prefix('events')->controller(EventController::class)->group(function () {
    Route::get('/', 'index')->middleware('jwt');
    Route::get('/{eventId}', 'show')->whereNumber('eventId')->middleware('jwt');
    Route::post('/', 'store')->middleware('role:'.Roles::list(Roles::ADMINS));
    Route::put('/{eventId}', 'update')->whereNumber('eventId')->middleware('role:'.Roles::list(Roles::ADMINS));
    Route::delete('/{eventId}', 'destroy')->whereNumber('eventId')->middleware('role:'.Roles::list(Roles::ADMINS));
});

// --- signup and forgot password (#93's routers/signup.py), all public ------------
// Per-email limits live in EmailCodes: one code a minute, 5 wrong tries an hour.
// throttle:email-codes adds a per-address limit (AppServiceProvider).
Route::prefix('auth')->controller(SignupController::class)->group(function () {
    Route::get('/signup-options', 'options');
    Route::middleware('throttle:email-codes')->group(function () {
        Route::post('/signup', 'signup');
        Route::post('/verify-email', 'verify');
        Route::post('/resend-code', 'resend');
        Route::post('/forgot-password', 'forgot');
        Route::post('/reset-password', 'reset');
    });
});

// --- exam papers (routers/exams.py) -------------------------------------------
// The Archive's: students and admins only (decided 3 Dec; staff have none).
Route::prefix('exam-papers')->controller(ExamPaperController::class)->middleware('role:'.Roles::list(Roles::ARCHIVE))->group(function () {
    Route::get('/', 'index');
    // A student's upload waits for an admin's review (UploadReview). New in PHP.
    Route::post('/', 'store')->middleware('throttle:uploads');
    Route::get('/{paperId}', 'show')->whereNumber('paperId');
    Route::get('/{paperId}/download', 'download')->whereNumber('paperId');
    Route::delete('/{paperId}', 'destroy')->whereNumber('paperId');
    // Admins only (the Archive is admin-run since 1 Dec; checked again in UploadReview::decide)
    Route::post('/{paperId}/approve', 'approve')->whereNumber('paperId')->middleware('role:'.Roles::ADMIN);
    Route::post('/{paperId}/reject', 'reject')->whereNumber('paperId')->middleware('role:'.Roles::ADMIN);
});

// --- health -------------------------------------------------------------------
Route::get('/health', HealthController::class);

// --- lecture materials (routers/materials.py) --------------------------------
// The Archive's: students and admins only (decided 3 Dec; teachers don't upload here).
Route::prefix('lecture-materials')->controller(LectureMaterialController::class)->middleware('role:'.Roles::list(Roles::ARCHIVE))->group(function () {
    Route::get('/', 'index');
    // A student's upload waits for an admin's review (UploadReview). New in PHP.
    Route::post('/', 'store')->middleware('throttle:uploads');
    Route::get('/by-course/{courseId}', 'byCourse')->whereNumber('courseId');   // before /{materialId}
    Route::get('/{materialId}', 'show')->whereNumber('materialId');
    Route::get('/{materialId}/download', 'download')->whereNumber('materialId');
    Route::delete('/{materialId}', 'destroy')->whereNumber('materialId');
    // Admins only (the Archive is admin-run since 1 Dec; checked again in UploadReview::decide)
    Route::post('/{materialId}/approve', 'approve')->whereNumber('materialId')->middleware('role:'.Roles::ADMIN);
    Route::post('/{materialId}/reject', 'reject')->whereNumber('materialId')->middleware('role:'.Roles::ADMIN);
});

// --- makeup classes (routers/makeup.py) --------------------------------------
Route::prefix('makeup')->controller(MakeupController::class)->group(function () {
    Route::post('/find-slots', 'findSlots')->middleware('role:'.Roles::list(Roles::STAFF));
    Route::post('/', 'store')->middleware('role:'.Roles::list(Roles::STAFF));
    Route::get('/', 'index')->middleware('jwt');
});

// --- notifications (routers/notifications.py) --------------------------------
Route::prefix('notifications')->controller(NotificationController::class)->middleware('jwt')->group(function () {
    Route::get('/', 'index');
    Route::get('/unread-count', 'unreadCount');
    Route::patch('/{notificationId}/read', 'markRead')->whereNumber('notificationId');
    Route::post('/read-all', 'markAllRead');
});

// --- rooms and reference data (routers/rooms.py) -----------------------------
Route::controller(RoomController::class)->group(function () {
    Route::get('/rooms', 'index')->middleware('jwt');
    Route::get('/rooms/empty', 'empty')->middleware('jwt');   // before /rooms/{roomId}
    Route::get('/rooms/{roomId}', 'show')->whereNumber('roomId')->middleware('jwt');
    Route::post('/rooms', 'store')->middleware('role:'.Roles::list(Roles::ADMINS));
    Route::put('/rooms/{roomId}', 'update')->whereNumber('roomId')->middleware('role:'.Roles::list(Roles::ADMINS));
    Route::get('/departments', 'departments')->middleware('jwt');
    Route::get('/courses', 'courses')->middleware('jwt');
    Route::get('/sections', 'sections')->middleware('jwt');   // new in PHP
    Route::put('/sections/{sectionId}', 'updateSection')->whereNumber('sectionId')->middleware('role:'.Roles::list(Roles::ADMINS));   // new in PHP
    Route::get('/teachers', 'teachers')->middleware('jwt');   // new in PHP
});

// --- software resources (routers/software.py) --------------------------------
// The Archive's: students read, admins keep the list (decided 3 Dec).
Route::prefix('software-resources')->controller(SoftwareResourceController::class)->group(function () {
    Route::get('/', 'index')->middleware('role:'.Roles::list(Roles::ARCHIVE));
    Route::get('/{itemId}', 'show')->whereNumber('itemId')->middleware('role:'.Roles::list(Roles::ARCHIVE));
    Route::post('/', 'store')->middleware('role:'.Roles::ADMIN);
    Route::put('/{itemId}', 'update')->whereNumber('itemId')->middleware('role:'.Roles::ADMIN);
    Route::delete('/{itemId}', 'destroy')->whereNumber('itemId')->middleware('role:'.Roles::ADMIN);
});

// --- swaps (routers/swaps.py) ------------------------------------------------
Route::prefix('swap-requests')->controller(SwapController::class)->group(function () {
    Route::post('/', 'store')->middleware('role:'.Roles::TEACHER);
    Route::get('/', 'index')->middleware('role:'.Roles::list(Roles::STAFF));
    Route::post('/{swapId}/approve', 'approve')->whereNumber('swapId')->middleware('role:'.Roles::list(Roles::ADMINS));
    Route::post('/{swapId}/reject', 'reject')->whereNumber('swapId')->middleware('role:'.Roles::list(Roles::ADMINS));
    Route::post('/{swapId}/cancel', 'cancel')->whereNumber('swapId')->middleware('role:'.Roles::TEACHER);
});

// --- timetable (routers/timetable.py) ----------------------------------------
Route::get('/timetable', [TimetableController::class, 'index'])->middleware('jwt');
Route::post('/timetable/import', [TimetableController::class, 'import'])->middleware(['role:'.Roles::list(Roles::ADMINS), 'throttle:imports']);
// One class by hand (new in PHP): the department's HOD or coordinator, or an admin (checked in the controller).
Route::controller(TimetableEntryController::class)->middleware('role:'.Roles::list(Roles::ADMINS))->group(function () {
    Route::post('/timetable', 'store');
    Route::put('/timetable/{entryId}', 'update')->whereNumber('entryId');
    Route::delete('/timetable/{entryId}', 'destroy')->whereNumber('entryId');
});

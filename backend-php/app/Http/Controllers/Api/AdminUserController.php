<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\AdminUserResource;
use App\Models\Department;
use App\Models\Section;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Security;
use App\Support\Identifiers;
use App\Support\Paging;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The admin's users screen ("What We Need for a Fully Working Website", 5-C).
 * Not in FastAPI: new in PHP. Admin only (routes/api.php).
 *
 *   GET /api/admin/users        filter by role / department, or only staff not linked yet
 *   PUT /api/admin/users/{id}   link a teacher record, give a staff role, set the department,
 *                               set a password (no-email accounts), fix a roll number
 *
 * Self-signup makes staff plain teachers with no teacher record. Linking is the
 * admin's "approval": it is what lets their timetable, swaps and makeup work.
 */
class AdminUserController extends Controller
{
    /** Staff roles an admin may give. Student accounts stay students (their email proves it). */
    private const STAFF_ROLES = [Roles::TEACHER, Roles::HOD, Roles::ADMIN];

    /** Roles that teach, so they need a teacher record. Admins never have one. */
    private const TEACHING_ROLES = [Roles::TEACHER, Roles::HOD];

    private const ROLL_TAKEN = 'That roll number belongs to another account';

    /**
     * Users by name. ?role=, ?department_id=, ?unlinked=true (teachers and HODs with
     * no teacher record: the ones waiting to be linked), ?skip=&limit= (X-Total-Count).
     */
    public function index(Request $request): JsonResponse
    {
        $q = $request->validate([
            'role' => ['nullable', 'string', 'in:'.implode(',', Roles::ALL)],
            'department_id' => ['nullable', 'integer'],
            'unlinked' => ['sometimes', 'in:true,false,1,0'],
        ]);

        $query = User::query()->with('teacher')->orderBy('name')
            ->when($q['role'] ?? null, fn (Builder $b, $role) => $b->where('role', $role))
            ->when($q['department_id'] ?? null, fn (Builder $b, $id) => $b->where('department_id', $id))
            ->when(in_array($q['unlinked'] ?? null, ['true', '1'], true),
                fn (Builder $b) => $b->whereIn('role', self::TEACHING_ROLES)->whereDoesntHave('teacher'));

        [$users, $total] = Paging::get($query, $request);

        return Paging::response(AdminUserResource::collection($users), $total);
    }

    /**
     * Changes only the fields sent:
     *   role           teacher, hod or admin; never your own; never for a student account
     *   department_id  an existing department, or null (not for a HOD; for a student
     *                  in a section, only that section's department)
     *   teacher_id     link this account to a teacher record (one account per record),
     *                  or null to unlink; staff accounts only
     *   password       a new password (8+ chars) for an account that can't reset its
     *                  own: no email, and not an admin; every older token stops working
     *   roll_number    a student's roll number (se-9244330), or null to free it for
     *                  the student it really belongs to; one account per roll number
     */
    public function update(UpdateUserRequest $request, int $userId): AdminUserResource
    {
        $data = $request->validated();

        $oldRole = null;
        $user = DB::transaction(function () use ($data, $userId, $request, &$oldRole) {
            $user = User::whereKey($userId)->lockForUpdate()->first() ?? abort(404, 'User not found');
            $oldRole = $user->role;

            if (array_key_exists('role', $data) && $data['role'] !== $user->role) {
                if ($user->id === $request->user()->id) {
                    abort(400, "You can't change your own role");
                }
                if ($user->role === Roles::STUDENT || ! in_array($data['role'], self::STAFF_ROLES, true)) {
                    abort(400, 'Only staff accounts can get a staff role (teacher, hod or admin)');
                }
                $user->role = $data['role'];
            }

            if (array_key_exists('department_id', $data)) {
                if ($data['department_id'] !== null && ! Department::whereKey($data['department_id'])->exists()) {
                    abort(400, 'Department not found');
                }
                // A student's department comes from their section; changing only one
                // of the two would leave them in a section of another department.
                if ($user->role === Roles::STUDENT && $user->section_id !== null
                    && ($data['department_id'] === null
                        || (int) Section::whereKey($user->section_id)->value('department_id') !== (int) $data['department_id'])) {
                    abort(400, "A student's department must match their section's department");
                }
                $user->department_id = $data['department_id'];
            }
            // A HOD without a department could never decide any swap (BE-07).
            if ($user->role === Roles::HOD && $user->department_id === null) {
                abort(400, 'department_id is required when role is hod');
            }
            // Accounts without an email (admin-made staff, roster students) can't use
            // forgot-password; the admin sets a new one and tells them. Old sessions end.
            // Never an account with an email (it has forgot-password, and this would be
            // a way into it) and never an admin's. The role it had BEFORE this request
            // counts, so {role: "teacher", password} can't slip past. This is not a wall
            // against a rogue admin: admins may change each other's roles, so demoting
            // first, in another request, still works. It keeps admin passwords out of
            // this screen, and every step is in the log (role changed, password set).
            if (array_key_exists('password', $data)) {
                // The admin check first: an admin with an email gets the admin message.
                if ($oldRole === Roles::ADMIN || $user->role === Roles::ADMIN) {
                    abort(400, "An admin's password can't be set here");
                }
                if ($user->email !== null) {
                    abort(400, 'This account has an email: its owner uses Forgot password');
                }
                $user->password_hash = Security::hashPassword($data['password']);
                $user->token_version = (int) $user->token_version + 1;
            }
            if (array_key_exists('roll_number', $data)) {
                $user->roll_number = $this->rollNumber($user, $data['roll_number']);
            }
            try {
                $user->save();
            } catch (UniqueConstraintViolationException) {   // taken by another account a moment ago
                abort(409, self::ROLL_TAKEN);
            }

            if (array_key_exists('teacher_id', $data)) {
                $this->link($user, $data['teacher_id']);
            }

            return $user;
        });

        if ($user->role !== $oldRole) {   // audit trail, only after the change was saved
            Log::info('Role changed', ['user_id' => $user->id, 'from' => $oldRole, 'to' => $user->role,
                'by' => $request->user()->id]);
        }
        if (array_key_exists('password', $data)) {   // never the password itself
            Log::info('Password set by admin', ['user_id' => $user->id, 'by' => $request->user()->id]);
        }

        return new AdminUserResource($user->fresh('teacher'));
    }

    /**
     * The checked roll number for this student, or null. Someone else may have
     * signed up with a student's roll number; signup then answers 409 "ask your
     * admin", and this is how the admin frees or corrects it.
     */
    private function rollNumber(User $user, ?string $raw): ?string
    {
        if ($user->role !== Roles::STUDENT) {
            abort(400, 'Only student accounts have a roll number');
        }
        if ($raw === null) {
            return null;
        }
        $roll = Identifiers::normalize($raw);
        if (! preg_match(Identifiers::ROLL_NUMBER_PATTERN, $roll)) {
            abort(400, 'Roll number should look like se-9244330');
        }
        // A roster student's identifier is their roll number, so both columns count.
        $taken = User::whereKeyNot($user->id)
            ->where(fn (Builder $b) => $b->where('roll_number', $roll)->orWhere('identifier', $roll))->exists();
        if ($taken) {
            abort(409, self::ROLL_TAKEN);
        }

        return $roll;
    }

    /** Points the teacher record at this account (and frees the record it had before), or unlinks. */
    private function link(User $user, ?int $teacherId): void
    {
        if ($teacherId === null) {
            Teacher::where('user_id', $user->id)->update(['user_id' => null]);

            return;
        }
        if (! in_array($user->role, self::STAFF_ROLES, true)) {
            abort(400, 'Only staff accounts can be linked to a teacher record');
        }
        $teacher = Teacher::whereKey($teacherId)->lockForUpdate()->first() ?? abort(400, 'Teacher not found');
        if ($teacher->user_id !== null && $teacher->user_id !== $user->id) {
            abort(409, 'That teacher record is already linked to another account');
        }

        Teacher::where('user_id', $user->id)->whereKeyNot($teacher->id)->update(['user_id' => null]);
        $teacher->update(['user_id' => $user->id]);
    }
}

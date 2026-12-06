<?php

namespace App\Models;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** teachers table (backend/app/models/teacher.py). */
class Teacher extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['name', 'normalized_name', 'department_id', 'user_id', 'email'];

    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** The login account of this teacher; NULL until an admin links it. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The teacher record with this name, for an import into $departmentId (review
     * of #137). Names match ignoring case, the same rule in the timetable import
     * and the department lists (normalized_name is never set by either). Several
     * teachers can share a name: this department's comes first, then one with no
     * department, then the oldest of another department. The caller decides what
     * another department's record means (the timetable import uses it: teachers
     * teach other departments' sections; the teachers list refuses it).
     */
    public static function bestMatch(string $name, int $departmentId, bool $lock = false): ?self
    {
        return self::whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->orderByRaw('CASE WHEN department_id = ? THEN 0 WHEN department_id IS NULL THEN 1 ELSE 2 END', [$departmentId])
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    /**
     * Links $user to the teacher record that has their email, when the same rules
     * hold for the department lists and for signup (review of #137): a teacher,
     * HOD or coordinator account with no record yet; a record with no account; the
     * same department, or one of them has none. Anything else waits for a
     * coordinator or an admin to link by hand. Only an account whose email a code
     * proved (email_verified_at set) is linked, and emails are lowercase on both
     * sides (signup, admin:create and the import all lowercase them). Returns
     * whether it linked.
     */
    public static function linkByEmail(User $user, ?self $teacher = null): bool
    {
        if ($user->email === null || $user->email_verified_at === null || ! in_array($user->role, Roles::DEPARTMENT_STAFF, true)
            || self::where('user_id', $user->id)->exists()) {
            return false;
        }
        $teacher ??= self::where('email', $user->email)->first();
        if ($teacher === null || $teacher->user_id !== null || $teacher->email !== $user->email) {
            return false;
        }
        if ($teacher->department_id !== null && $user->department_id !== null
            && (int) $teacher->department_id !== (int) $user->department_id) {
            return false;
        }

        // conditional, so two requests can't both link the same record
        $linked = self::whereKey($teacher->id)->whereNull('user_id')->update(['user_id' => $user->id]) === 1;
        if ($linked) {
            $teacher->user_id = $user->id;
        }

        return $linked;
    }
}

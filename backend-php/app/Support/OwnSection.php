<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * A student reads their own section's classes only: GET /api/timetable and
 * GET /api/makeup (Amna's review of #134). Without section_id a student gets
 * their own section's; another section's id is a 403; a student with no
 * section gets an empty list. Staff are not limited here: the Timetable app
 * shows them every section.
 */
final class OwnSection
{
    public static function limit(Builder $query, User $user, mixed $asked): void
    {
        if (Roles::of($user) !== Roles::STUDENT) {
            return;
        }
        if ($asked && (int) $asked !== $user->section_id) {   // 0 or none means "mine"
            abort(403, "Students can only see their own section's classes");
        }
        $user->section_id === null
            ? $query->whereRaw('1 = 0')
            : $query->where('section_id', $user->section_id);
    }
}

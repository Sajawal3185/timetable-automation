<?php

namespace App\Support;

/** backend/app/utils/instructor.py: one rule for the instructor name on exam papers and lecture materials. */
final class InstructorName
{
    /**
     * The instructor name to store.
     *  1. A teacher's upload is filed under their own name. Since 3 Dec staff get
     *     403 on the Archive's routes, so this only covers older code paths and tests.
     *  2. An admin may name another instructor: a given name that is not blank is
     *     used (trimmed). (Before 3 Dec HODs could too.)
     *  3. Otherwise the uploader's own name is used ("Unknown" if they have none).
     *  4. A student (student uploads, new in PHP) is never the instructor: the name
     *     they give is used, or null when they give none.
     *
     * $uploader is anything with name and role (a User, or a plain object in tests).
     */
    public static function resolve(?string $given, object $uploader): ?string
    {
        $role = strtolower((string) ($uploader->role ?? ''));   // role check ignores case
        $given = Text::strip($given);
        if ($role === 'student') {
            return $given !== '' ? $given : null;
        }

        $own = Text::strip((string) ($uploader->name ?? ''));
        if ($own === '') {
            $own = 'Unknown';
        }
        if ($role === 'teacher') {
            return $own;
        }

        return $given !== '' ? $given : $own;
    }
}

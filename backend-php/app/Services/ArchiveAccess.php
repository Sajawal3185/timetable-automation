<?php

namespace App\Services;

use App\Models\User;
use App\Support\Roles;

/**
 * Who may delete an uploaded exam paper or lecture material. A rule that needs
 * data lives in a service, not in the controller (CONVENTIONS.md "Who may call it").
 */
final class ArchiveAccess
{
    /** The uploader, or an admin. (Python also let an HOD; the Archive is admin-run since 1 Dec.) */
    public static function canDelete(User $user, ?int $uploadedBy): bool
    {
        return ($uploadedBy !== null && $uploadedBy === $user->id)
            || Roles::of($user) === Roles::ADMIN;
    }
}

<?php

namespace App\Services;

use App\Models\Course;
use App\Models\ExamPaper;
use App\Models\LectureMaterial;
use App\Models\User;
use App\Support\Fmt;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Student uploads and their review (new in PHP). One set of rules for exam papers
 * and lecture materials:
 *
 *  - Anyone logged in may upload. A student's upload, and a teacher's whose account
 *    is not linked to a teacher record yet (decision D2), starts "pending"; other
 *    staff uploads are "approved" at once.
 *  - ONE reviewer decides (decision D1): an admin, or the HOD of the course's
 *    department. Approve or reject (with an optional note); the uploader is told.
 *  - Lists and by-course show approved rows only. ?mine=true shows your own uploads
 *    in every status; ?status=pending|rejected|approved is for reviewers (a HOD sees
 *    only their department's courses). A pending or rejected row is visible (show,
 *    download) to its uploader and its reviewers only; to anyone else it is a 404.
 */
final class UploadReview
{
    public const NOTE_MAX = 300;

    /**
     * Files an uploader who is reviewed (a student, an unlinked teacher) may send:
     * no .doc / .ppt (old Office files can carry macros), no .zip or .txt. A reviewer
     * downloads every one of these, so only formats that open safely are taken.
     */
    public const REVIEWED_EXTENSIONS = ['.pdf', '.png', '.jpg', '.jpeg', '.pptx', '.docx'];

    /** The file types $status's uploader may send, out of what the archive allows. */
    public static function allowedExtensions(array $all, string $status): array
    {
        return $status === ExamPaper::PENDING ? array_values(array_intersect($all, self::REVIEWED_EXTENSIONS)) : $all;
    }

    /** Uploads per hour: a reviewed uploader gets 30, other staff 200 (the "uploads" rate limit). */
    public static function hourlyLimit(?User $user): int
    {
        return $user !== null && self::initialStatus($user) === ExamPaper::APPROVED ? 200 : 30;
    }

    /** pending or approved, for a new upload by $user. */
    public static function initialStatus(User $user): string
    {
        $role = Roles::of($user);
        if ($role === Roles::STUDENT) {
            return ExamPaper::PENDING;
        }
        if ($role === Roles::TEACHER && ! $user->teacher()->exists()) {
            return ExamPaper::PENDING;   // D2: not linked yet, so nobody vouches for them
        }

        return ExamPaper::APPROVED;
    }

    /** An admin, or the HOD of the course's department. */
    public static function canReview(User $user, ?Course $course): bool
    {
        $role = Roles::of($user);

        return $role === Roles::ADMIN
            || ($role === Roles::HOD && $course !== null && $user->department_id !== null
                && (int) $user->department_id === (int) $course->department_id);
    }

    /** Approved rows are public; others only to their uploader and reviewers. */
    public static function canSee(User $user, ExamPaper|LectureMaterial $row): bool
    {
        return $row->status === ExamPaper::APPROVED
            || (int) $row->uploaded_by === (int) $user->id
            || self::canReview($user, $row->course);
    }

    /**
     * The row, or a 404 when it does not exist or $user may not see it (a pending or
     * rejected upload looks the same as a missing one). Used by show, download and delete.
     *
     * @param  class-string<ExamPaper|LectureMaterial>  $model
     */
    public static function findVisible(string $model, int $id, User $user, string $notFound): ExamPaper|LectureMaterial
    {
        $row = $model::find($id);
        if ($row === null || ! self::canSee($user, $row)) {
            abort(404, $notFound);
        }

        return $row;
    }

    /**
     * The status part of a list query (see the class comment). Adds its own query
     * parameters' validation; 403 when a non-reviewer asks for other people's
     * pending or rejected uploads.
     */
    public static function scopeList(Builder $query, Request $request): Builder
    {
        $q = $request->validate([
            'status' => ['nullable', 'in:'.implode(',', ExamPaper::STATUSES)],
            'mine' => ['sometimes', 'in:true,false,1,0'],
        ]);
        $user = $request->user();
        $table = $query->getModel()->getTable();
        $status = $q['status'] ?? null;

        if (in_array($q['mine'] ?? null, ['true', '1'], true)) {
            $query->where("$table.uploaded_by", $user->id);

            return $status ? $query->where("$table.status", $status) : $query;
        }
        if ($status === null || $status === ExamPaper::APPROVED) {
            return $query->where("$table.status", ExamPaper::APPROVED);
        }

        $role = Roles::of($user);
        if (! in_array($role, Roles::ADMINS, true)) {
            abort(403, 'Only an HOD or admin can see uploads waiting for review');
        }
        $query->where("$table.status", $status);
        if ($role === Roles::HOD) {   // their department's courses only
            $query->whereHas('course', fn (Builder $c) => $c->where('department_id', $user->department_id ?? 0));
        }

        return $query;
    }

    /**
     * Approve a pending (or rejected) upload, or reject a pending one. 403 / 409 otherwise.
     * The status is checked again on the row locked inside the transaction, so an HOD
     * and an admin deciding at the same moment can't both win (the second gets 409).
     * On approve, a reviewer may correct the instructor name a student typed.
     */
    public static function decide(ExamPaper|LectureMaterial $row, User $reviewer, bool $approve, ?string $note, string $what, ?string $instructor = null): ExamPaper|LectureMaterial
    {
        if (! self::canReview($reviewer, $row->course)) {
            abort(403, "Only an admin or the course department's HOD can review this $what");
        }
        $allowed = $approve ? [ExamPaper::PENDING, ExamPaper::REJECTED] : [ExamPaper::PENDING];
        $note = trim((string) $note);
        $instructor = trim((string) $instructor);

        return DB::transaction(function () use ($row, $reviewer, $approve, $note, $what, $allowed, $instructor) {
            $fresh = $row->newQuery()->lockForUpdate()->findOrFail($row->getKey());
            if (! in_array($fresh->status, $allowed, true)) {
                abort(409, "This $what is already {$fresh->status}");
            }

            $fresh->forceFill([
                'status' => $approve ? ExamPaper::APPROVED : ExamPaper::REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $note !== '' ? $note : null,
            ]);
            if ($approve && $instructor !== '') {
                $fresh->instructor_name = $instructor;
            }
            $fresh->save();

            if ((int) $fresh->uploaded_by !== (int) $reviewer->id) {
                $message = $approve
                    ? "Your $what \"{$fresh->title}\" was approved and is now public."
                    : "Your $what \"{$fresh->title}\" was not approved.".($note !== '' ? " Reason: $note" : '');
                Notifier::notifyMany([$fresh->uploaded_by], $approve ? 'upload_approved' : 'upload_rejected', $message, $fresh->id);
            }

            return $fresh;
        });
    }

    /**
     * Tells the reviewers of the course (admins, the department's HODs) that an upload
     * waits. The upload is already saved: if telling them fails, that is logged, not
     * answered as a 500 (a retry would only upload the file twice).
     */
    public static function notifyReviewers(ExamPaper|LectureMaterial $row, User $uploader, string $what): void
    {
        try {
            self::tellReviewers($row, $uploader, $what);
        } catch (Throwable $e) {
            Log::error('Upload review: reviewers not notified', ['upload' => $row->getTable().'#'.$row->getKey(), 'error' => $e->getMessage()]);
        }
    }

    private static function tellReviewers(ExamPaper|LectureMaterial $row, User $uploader, string $what): void
    {
        $course = $row->course;
        $ids = User::where('is_active', true)
            ->where(fn (Builder $w) => $w->where('role', Roles::ADMIN)
                ->orWhere(fn (Builder $h) => $h->where('role', Roles::HOD)->where('department_id', $course?->department_id ?? 0)))
            ->whereKeyNot($uploader->id)
            ->pluck('id')->all();

        Notifier::notifyMany($ids, 'upload_pending',
            "New $what waiting for review: \"{$row->title}\" ({$course?->code}) by {$uploader->name}.", $row->id);
    }

    /** Status fields for the API resources. */
    public static function fields(Model $row): array
    {
        return [
            'status' => $row->status ?? ExamPaper::APPROVED,
            'review_note' => $row->review_note,
            'reviewed_at' => Fmt::dateTime($row->reviewed_at),
        ];
    }
}

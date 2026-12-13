<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Since 1 Dec only admins review Archive uploads (review of #131). An
 * upload_pending notification now leads anyone who is not an admin to a 404, so
 * those go: HODs', and also a former HOD's who has been made a teacher since
 * (review of #131). Admins' notifications, and every other type, stay.
 *
 * Uploads that were waiting for an HOD are now in the admins' queue as they are.
 * Don't rely on the admins' old notifications to find them: until 1 Dec
 * tellReviewers() logged a failed notice and moved on, and skipped inactive
 * admins, so some uploads may never have reached an admin. The queue itself,
 * GET .../?status=pending, is the source of truth, and DEPLOY.md says to open it
 * once at cutover, after making the admins.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('notifications')
            ->where('type', 'upload_pending')
            ->whereNotIn('user_id', DB::table('users')->select('id')->where('role', 'admin'))
            ->delete();
    }

    public function down(): void
    {
        // Deleted notifications can't come back; nothing to undo.
    }
};

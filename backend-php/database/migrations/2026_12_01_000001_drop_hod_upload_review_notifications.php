<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Since 1 Dec only admins review Archive uploads (review of #131). HODs were told
 * about uploads waiting for review before that; those notifications now lead to
 * a 404 for them, so they go. Admins' notifications, and every other type, stay.
 * Uploads that were waiting for an HOD are now in the admins' queue as they are.
 * The admins were told about them already: until 1 Dec every upload_pending went
 * to the active admins AND the department's HOD. Only an admin made after an
 * upload (admin:create) has no notice for it, so DEPLOY.md says to open the
 * review queue (?status=pending) once after making the admins.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('notifications')
            ->where('type', 'upload_pending')
            ->whereIn('user_id', DB::table('users')->select('id')->where('role', 'hod'))
            ->delete();
    }

    public function down(): void
    {
        // Deleted notifications can't come back; nothing to undo.
    }
};

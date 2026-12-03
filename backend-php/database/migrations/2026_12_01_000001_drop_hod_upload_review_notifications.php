<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Since 1 Dec only admins review Archive uploads (review of #131). HODs were told
 * about uploads waiting for review before that; those notifications now lead to
 * a 404 for them, so they go. Admins' notifications, and every other type, stay.
 * Uploads that were waiting for an HOD are now in the admins' queue as they are.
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

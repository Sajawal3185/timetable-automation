<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Since #140 the Archive is for students and admins only. A teacher's, HOD's or
 * coordinator's old upload_* notification (their paper was approved or rejected,
 * or an upload waited for them) now leads to a page they can't open, so those go
 * (review of #140 and #142, as #131 did for HODs). Students' and admins'
 * notifications, and every other type (swaps, makeups), stay.
 */
return new class extends Migration
{
    private const UPLOAD_TYPES = ['upload_pending', 'upload_approved', 'upload_rejected'];

    public function up(): void
    {
        DB::table('notifications')
            ->whereIn('type', self::UPLOAD_TYPES)
            ->whereNotIn('user_id', DB::table('users')->select('id')->whereIn('role', ['student', 'admin']))
            ->delete();
    }

    public function down(): void
    {
        // Deleted notifications can't come back; nothing to undo.
    }
};

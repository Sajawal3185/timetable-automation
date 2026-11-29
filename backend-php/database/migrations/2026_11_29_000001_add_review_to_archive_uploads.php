<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Student uploads (new in PHP, not in FastAPI). Anyone may now upload an exam paper
 * or lecture material; a student's upload waits as "pending" until one HOD (of the
 * course's department) or an admin approves it (decision D1). Only approved rows are
 * public. Rows that existed before this migration were made by staff: "approved".
 */
return new class extends Migration
{
    private const TABLES = ['exam_papers', 'lecture_materials'];

    private const NOTIFICATION_TYPES = ['schedule_changed', 'swap_requested', 'swap_approved', 'swap_rejected', 'makeup_added'];

    private const NEW_TYPES = ['upload_pending', 'upload_approved', 'upload_rejected'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->enum('status', ['pending', 'approved', 'rejected'])->default('approved')->index();
                $table->foreignId('reviewed_by')->nullable()->constrained('users');
                $table->dateTime('reviewed_at')->nullable();
                $table->string('review_note', 300)->nullable();
            });
        }

        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('type', [...self::NOTIFICATION_TYPES, ...self::NEW_TYPES])->change();
        });
    }

    public function down(): void
    {
        DB::table('notifications')->whereIn('type', self::NEW_TYPES)->delete();
        Schema::table('notifications', function (Blueprint $table) {
            $table->enum('type', self::NOTIFICATION_TYPES)->change();
        });

        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['reviewed_by']);
                $table->dropIndex(['status']);
                $table->dropColumn(['status', 'reviewed_by', 'reviewed_at', 'review_note']);
            });
        }
    }
};

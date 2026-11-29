<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up to 2026_11_29_000001 (review of PR #126; 000001 already ran on staging,
 * so it is not edited):
 *  - the lists ask "WHERE course_id = ? AND status = 'approved'": one (course_id, status)
 *    index instead of a lone status index;
 *  - reviewed_by becomes NULL when the reviewer's account is deleted, instead of
 *    blocking the delete.
 */
return new class extends Migration
{
    private const TABLES = ['exam_papers', 'lecture_materials'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['reviewed_by']);
                $table->dropIndex(['status']);
            });
            Schema::table($name, function (Blueprint $table) {
                $table->index(['course_id', 'status']);
                $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['reviewed_by']);
                $table->dropIndex(['course_id', 'status']);
            });
            Schema::table($name, function (Blueprint $table) {
                $table->index('status');
                $table->foreign('reviewed_by')->references('id')->on('users');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The Archive's software page lists, for each tool, the courses that use it and
// the systems it runs on, and filters by both (decided 3 Dec: admins keep the
// list here, no longer in frontend/js/resources.js). Plain text, comma-separated:
// courses is "Object Oriented Programming, Data Structures" (course names, not
// rows: one tool serves courses of every department), platforms is
// "Windows, macOS, Linux". course_id stays for a tool of one course.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('software_resources', function (Blueprint $table) {
            $table->string('courses', 500)->nullable();
            $table->string('platforms', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('software_resources', function (Blueprint $table) {
            $table->dropColumn(['courses', 'platforms']);
        });
    }
};

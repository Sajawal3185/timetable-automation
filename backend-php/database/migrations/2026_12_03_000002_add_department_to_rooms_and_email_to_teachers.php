<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Department data (decided 3 Dec):
//  - rooms.department_id: the department a room belongs to, or NULL for a shared
//    room (every room until now). A HOD or coordinator manages their own
//    department's rooms; shared ones are the admins'. Makeups use the section's
//    department's rooms and the shared ones.
//  - teachers.email: the NUML email from the coordinator's teachers list. When a
//    teacher with that email signs up (or already has), their account is linked
//    to the record without anyone doing it by hand. One record per email.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->index()->constrained('departments')->nullOnDelete();
        });
        Schema::table('teachers', function (Blueprint $table) {
            $table->string('email', 150)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('teachers', function (Blueprint $table) {
            $table->dropUnique(['email']);
            $table->dropColumn('email');
        });
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
        });
    }
};

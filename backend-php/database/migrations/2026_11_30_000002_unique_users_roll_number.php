<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// One account per roll number (review of #128). SignupController checks first
// for a friendly 409, but two verifies at the same moment could both pass that
// check; the index makes the second insert fail. NULLs don't clash (staff and
// roster students have none), in MySQL and SQLite alike. Roll numbers are saved
// trimmed and lowercased (Identifiers::normalize), so the index sees one spelling.
//
// If a database already has two accounts with one roll number, this migration
// fails, docker/start.sh stops (set -e) and Render keeps the previous deploy.
// Look before deploying:
//   SELECT roll_number, COUNT(*) FROM users WHERE roll_number IS NOT NULL
//   GROUP BY roll_number HAVING COUNT(*) > 1;
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unique('roll_number', 'uq_users_roll_number');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('uq_users_roll_number');
        });
    }
};

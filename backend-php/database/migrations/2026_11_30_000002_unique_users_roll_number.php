<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// One account per roll number (review of #128). SignupController checks first
// for a friendly 409, but two verifies at the same moment could both pass that
// check; the index makes the second insert fail. It covers roll_number against
// roll_number only: a roster account whose IDENTIFIER is that roll number,
// created at the very moment of a signup, can still slip past (accepted; an
// admin fixes it with PUT /api/admin/users/{id} {roll_number}).
//
// NULLs don't clash (staff and roster students have none), in MySQL and SQLite
// alike. New rows are saved trimmed and lowercased (Identifiers::normalize).
//
// Older rows may not be, and MySQL's default collation compares "SE-1", "se-1"
// and "se-1 " as equal, so the index would fail on them with a bare integrity
// error. duplicates() looks first, ignoring case and spaces, and stops with the
// list. docker/start.sh then stops (set -e) and Render keeps the previous
// deploy: free or fix one of each pair, then deploy again.
return new class extends Migration
{
    public function up(): void
    {
        // A blank roll number is no roll number. Older rows could hold '' (before
        // ConvertEmptyStringsToNull and Identifiers::normalize); several of them
        // would be reported as duplicates of each other and stop the deploy.
        DB::table('users')->whereNotNull('roll_number')->whereRaw("TRIM(roll_number) = ''")
            ->update(['roll_number' => null]);

        $found = $this->duplicates();
        if ($found !== []) {
            throw new RuntimeException("Can't make roll numbers unique: more than one account has "
                .implode('; ', array_map(fn ($roll, $ids) => "$roll (user ids $ids)", array_keys($found), $found))
                .'. Clear or correct all but one (PUT /api/admin/users/{id} {"roll_number": ...}), then migrate again.');
        }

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

    /**
     * Roll numbers more than one account has, ignoring case and outer spaces:
     * ['se-9244330' => '4,17'].
     *
     * @return array<string, string>
     */
    public function duplicates(): array
    {
        return DB::table('users')->whereNotNull('roll_number')
            ->selectRaw('LOWER(TRIM(roll_number)) AS roll, GROUP_CONCAT(id) AS ids')
            ->groupByRaw('LOWER(TRIM(roll_number))')->havingRaw('COUNT(*) > 1')
            ->orderBy('roll')->pluck('ids', 'roll')
            // GROUP_CONCAT's order is up to the database: sort the ids here
            ->map(fn ($ids) => collect(explode(',', (string) $ids))->sort(SORT_NUMERIC)->implode(','))->all();
    }
};

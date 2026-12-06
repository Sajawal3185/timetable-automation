<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The coordinator role (decided 3 Dec) and one HOD / one coordinator per department.
//
//  - MySQL's role CHECK (2026_11_12_000003) gets 'coordinator'. SQLite has no
//    such CHECK, so nothing to do there. The Python backend's Alembic migration
//    made the same CHECK with the same name (op.f('ck_users_user_role_lowercase'),
//    used as written), so production has it too; up() still looks it up first and
//    stops with the names it found if it isn't there (review of #136).
//  - lead_department_id is the department_id of a HOD or coordinator and NULL for
//    everyone else (a generated column, never written). UNIQUE (role,
//    lead_department_id) then allows one HOD and one coordinator per department;
//    NULLs don't clash. RoleChange checks first for a friendly 409 naming who has
//    the role; the index stops two requests at the same moment.
//
// Older data may already have two HODs in one department; duplicates() looks
// first and stops with the list, like 2026_11_30_000002. Change one of each pair
// to teacher (PUT /api/admin/users/{id} {"role": "teacher"}) and deploy again.
return new class extends Migration
{
    private const CHECK = 'ck_users_user_role_lowercase';

    public function up(): void
    {
        $found = $this->duplicates();
        if ($found !== []) {
            throw new RuntimeException('Only one HOD per department is allowed now, but '
                .implode('; ', array_map(fn ($key, $ids) => "$key has user ids $ids", array_keys($found), $found))
                .'. Change all but one to teacher, then migrate again.');
        }

        if (DB::getDriverName() === 'mysql') {
            $this->mustHaveTheCheck();
            DB::statement('ALTER TABLE users DROP CHECK '.self::CHECK);
            DB::statement('ALTER TABLE users ADD CONSTRAINT '.self::CHECK." CHECK (role COLLATE utf8mb4_bin IN ('student', 'teacher', 'hod', 'coordinator', 'admin'))");
        }

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('lead_department_id')->nullable()
                ->virtualAs("CASE WHEN role IN ('hod', 'coordinator') THEN department_id END");
        });
        Schema::table('users', function (Blueprint $table) {
            $table->unique(['role', 'lead_department_id'], 'uq_users_one_lead_per_department');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('uq_users_one_lead_per_department');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('lead_department_id');
        });
        // Fails while coordinators exist: change them to teacher first.
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE users DROP CHECK '.self::CHECK);
            DB::statement('ALTER TABLE users ADD CONSTRAINT '.self::CHECK." CHECK (role COLLATE utf8mb4_bin IN ('student', 'teacher', 'hod', 'admin'))");
        }
    }

    /**
     * Stops before any change if the users table has no CHECK by that name: an
     * ALTER would fail half-way otherwise (MySQL can't roll DDL back), and the
     * message lists the CHECKs that do exist, so the right name can be put in.
     */
    private function mustHaveTheCheck(): void
    {
        $checks = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())->where('TABLE_NAME', 'users')
            ->where('CONSTRAINT_TYPE', 'CHECK')->pluck('CONSTRAINT_NAME')->all();
        if (! in_array(self::CHECK, $checks, true)) {
            throw new RuntimeException('users has no CHECK named '.self::CHECK.'; it has: '
                .($checks === [] ? 'none' : implode(', ', $checks)).'. Nothing was changed.');
        }
    }

    /**
     * Departments with more than one HOD (or coordinator): ['hod in department 3' => '4,17'].
     *
     * @return array<string, string>
     */
    public function duplicates(): array
    {
        return DB::table('users')->whereIn('role', ['hod', 'coordinator'])->whereNotNull('department_id')
            ->selectRaw('role, department_id, GROUP_CONCAT(id) AS ids')
            ->groupBy('role', 'department_id')->havingRaw('COUNT(*) > 1')
            ->orderBy('role')->orderBy('department_id')->get()
            ->mapWithKeys(fn ($r) => ["{$r->role} in department {$r->department_id}" => collect(explode(',', (string) $r->ids))->sort(SORT_NUMERIC)->implode(',')])
            ->all();
    }
};

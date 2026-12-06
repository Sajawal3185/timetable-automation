<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 2026_12_04_000002: grades saved with the old A- / B- / C- scale move to NUML's. */
class GradeScaleMigrationTest extends TestCase
{
    public function test_old_grades_move_into_the_numl_range_that_holds_their_points(): void
    {
        $user = User::factory()->student()->create();
        // the last three: not normalized (lowercase, an inner space, a leading space), each
        // within the column's 3 characters, which MySQL enforces and SQLite doesn't
        foreach (['A-', 'B-', 'C-', 'B+', 'A', 'a-', 'b -', ' c-'] as $i => $grade) {
            DB::table('grade_records')->insert(['user_id' => $user->id, 'term' => 'Fall 2025', 'course_code' => "C-$i",
                'credit_hours' => 3, 'grade' => $grade, 'created_at' => now()]);
        }

        (require database_path('migrations/2026_12_04_000002_map_old_grades_to_numl_scale.php'))->up();

        $this->assertSame(['B+', 'C+', 'D+', 'B+', 'A', 'B+', 'C+', 'D+'], DB::table('grade_records')->orderBy('id')->pluck('grade')->all());
        $this->asUser($user)->getJson('/api/gpa/summary')->assertOk();   // no unknown grade left
    }
}

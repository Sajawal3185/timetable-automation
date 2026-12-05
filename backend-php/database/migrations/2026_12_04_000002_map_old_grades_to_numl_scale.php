<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// GpaCalculator now uses NUML's grading scale (A+ ... F; decided 3 Dec), which has
// no A-, B- or C-. A grade saved with the old scale would make GET /api/gpa/summary
// fail, so each moves to the NUML grade whose range holds its old points:
// A- (3.67) is in B+ (3.50-3.99), B- (2.67) in C+ (2.50-2.99), C- (1.67) in D+ (1.50-1.99).
// Letters both scales share (B+, C+, D+ ...) stay as the student typed them.
// Grades are saved normalized (GpaCalculator::normalizeGrade), but rows copied
// from elsewhere might not be: "a-" and " A - " move too (review of #145).
//
// GPA is never stored, only worked out on read, so nothing else changes. A
// student whose grade moved sees a lower GPA (A- 3.67 becomes B+ 3.50): points
// were chosen over percentages on purpose, see the PR. Back up grade_records
// first (DEPLOY.md): down() can't undo this.
return new class extends Migration
{
    private const MOVES = ['A-' => 'B+', 'B-' => 'C+', 'C-' => 'D+'];

    public function up(): void
    {
        foreach (self::MOVES as $old => $new) {
            DB::table('grade_records')->whereRaw("UPPER(REPLACE(TRIM(grade), ' ', '')) = ?", [$old])->update(['grade' => $new]);
        }
    }

    public function down(): void
    {
        // The old letters can't be told apart from grades typed as B+, C+ or D+.
    }
};

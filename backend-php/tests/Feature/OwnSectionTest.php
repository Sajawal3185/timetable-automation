<?php

namespace Tests\Feature;

use App\Models\MakeupClass;
use App\Models\Section;
use App\Models\TimetableEntry;
use App\Models\User;
use App\Services\DemoSeed;
use Tests\TestCase;

/**
 * A student reads their own section's timetable and makeups only (Amna's review
 * of #134): GET /api/timetable and GET /api/makeup. Staff still see every section.
 */
class OwnSectionTest extends TestCase
{
    private User $student;

    private Section $mine;

    private Section $other;

    protected function setUp(): void
    {
        parent::setUp();
        DemoSeed::run('demo-password-1');
        $this->student = User::where('identifier', 'se-9244330')->sole();   // BSSE-5A
        $this->mine = Section::where('name', 'BSSE-5A')->sole();
        $this->other = Section::where('name', 'BSSE-5B')->sole();

        // one scheduled makeup in each section
        foreach ([$this->mine, $this->other] as $section) {
            $entry = TimetableEntry::where('section_id', $section->id)->first();
            MakeupClass::create([
                'course_id' => $entry->course_id, 'teacher_id' => $entry->teacher_id, 'section_id' => $section->id,
                'room_id' => $entry->room_id, 'day_of_week' => 'Saturday', 'start_time' => '08:30', 'end_time' => '10:00',
                'status' => 'scheduled',
            ]);
        }
    }

    public function test_a_student_gets_their_own_section_only(): void
    {
        $this->asUser($this->student);
        $sections = fn (string $url) => array_unique(array_column($this->getJson($url)->assertOk()->json(), 'section_id'));

        $this->assertSame([$this->mine->id], array_values($sections('/api/timetable?section_id='.$this->mine->id)));
        $this->assertSame([$this->mine->id], array_values($sections('/api/timetable')));            // no section_id: theirs
        $this->assertSame([$this->mine->id], array_values($sections('/api/timetable?day=Monday'))); // other filters stay inside it
        $this->assertSame([$this->mine->id], array_values($sections('/api/makeup')));
        $this->assertSame([$this->mine->id], array_values($sections('/api/makeup?section_id='.$this->mine->id)));
    }

    public function test_another_section_is_a_403_for_a_student(): void
    {
        $this->asUser($this->student);
        $detail = ['detail' => "Students can only see their own section's classes"];

        $this->getJson('/api/timetable?section_id='.$this->other->id)->assertForbidden()->assertExactJson($detail);
        $this->getJson('/api/makeup?section_id='.$this->other->id)->assertForbidden()->assertExactJson($detail);
    }

    public function test_a_student_without_a_section_gets_nothing(): void
    {
        $this->student->forceFill(['section_id' => null])->save();
        $this->asUser($this->student);

        $this->getJson('/api/timetable')->assertOk()->assertExactJson([]);
        $this->getJson('/api/makeup')->assertOk()->assertExactJson([]);
    }

    public function test_staff_still_see_every_section(): void
    {
        $this->asUser(User::where('identifier', 'tr-100201')->sole());

        $this->getJson('/api/timetable?section_id='.$this->other->id)->assertOk()->assertJsonPath('0.section_id', $this->other->id);
        $this->getJson('/api/makeup?section_id='.$this->other->id)->assertOk()->assertJsonCount(1);
        $this->assertCount(2, array_unique(array_column($this->getJson('/api/makeup')->json(), 'section_id')));
    }
}

<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Department;
use App\Models\MakeupClass;
use App\Models\Room;
use App\Models\Section;
use App\Models\Teacher;
use App\Models\TimetableEntry;
use Tests\TestCase;

/**
 * Makeup slots follow the section's shift (6 Dec on staging: a morning section,
 * whose day is 08:00-13:20, was offered 13:30-16:30). The shift's periods and
 * closing time are read from the department's timetable.
 */
class MakeupShiftHoursTest extends TestCase
{
    private const MORNING = [['08:00', '08:50'], ['08:55', '09:45'], ['09:50', '10:40'], ['10:45', '11:35'], ['11:40', '12:30'], ['12:30', '13:20']];

    private const EVENING = [['15:15', '16:05'], ['16:10', '17:00'], ['17:05', '17:55'], ['18:00', '18:50'], ['18:20', '19:10']];

    private Department $se;

    private Teacher $teacher;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        $this->se = Department::factory()->create(['code' => 'SE']);
        $this->teacher = Teacher::factory()->create(['department_id' => $this->se->id]);
        $this->course = Course::factory()->create(['department_id' => $this->se->id, 'is_lab' => false]);
        Room::factory()->count(3)->create(['capacity' => 60, 'department_id' => $this->se->id]);
        $this->asRole('admin');
    }

    public function test_a_morning_section_gets_morning_periods_only(): void
    {
        $this->day('BSSE - B35 V-A-Mor', self::MORNING, 'Tuesday');                  // the shift's periods
        $target = $this->day('BSSE - B34 VI-A-Mor', [['08:00', '08:50']], 'Monday');  // its own: one class

        $slots = $this->find($target, 180, 'Monday');
        $starts = array_column($slots, 'start_time');
        // 3 hours from a period start, ending by 13:20; 08:00 is its own class
        $this->assertSame(['08:55:00', '09:50:00'], $starts);
        $this->assertSame(['11:55:00', '12:50:00'], array_column($slots, 'end_time'));

        $hour = array_column($this->find($target, 50, 'Monday'), 'start_time');
        $this->assertSame(['08:55:00', '09:50:00', '10:45:00', '11:40:00', '12:30:00'], $hour, 'every period, none after the shift');
    }

    public function test_an_evening_section_gets_evening_periods(): void
    {
        $this->day('BSSE - B35 V-A-Mor', self::MORNING, 'Tuesday');
        $this->day('BSSE - B30 V-A-Eve', self::EVENING, 'Tuesday');
        $target = $this->day('BSSE - B31 IV-A-Eve', [['15:15', '16:05']], 'Thursday');

        $starts = array_column($this->find($target, 50, 'Monday'), 'start_time');
        $this->assertSame(['15:15:00', '16:10:00', '17:05:00', '18:00:00', '18:20:00'], $starts);
    }

    public function test_a_one_off_start_time_is_not_a_period(): void
    {
        // 4 sections x 6 periods = 24 classes, and one class at 09:45 (a slip in the file)
        foreach (['A', 'B', 'C', 'D'] as $letter) {
            $this->day("BSSE - B35 V-$letter-Mor", self::MORNING, 'Tuesday');
        }
        $odd = $this->day('BSSE - B33 VII-A-Mor', [['09:45', '10:35']], 'Wednesday');

        $starts = array_column($this->find($odd, 50, 'Monday'), 'start_time');
        $this->assertSame(['08:00:00', '08:55:00', '09:50:00', '10:45:00', '11:40:00', '12:30:00'], $starts);
    }

    public function test_untagged_sections_split_by_their_own_hours(): void
    {
        // Names without Mor/Eve (BSIT): the morning one's peers are the ones whose hours overlap its own
        $this->day('BSIT - B9 - 3', self::MORNING, 'Tuesday');
        $this->day('BSIT - E2 - 3', self::EVENING, 'Tuesday');
        $morning = $this->day('BSIT - B10 - 2', [['08:55', '09:45']], 'Friday');

        $starts = array_column($this->find($morning, 50, 'Monday'), 'start_time');
        $this->assertSame(['08:00:00', '08:55:00', '09:50:00', '10:45:00', '11:40:00', '12:30:00'], $starts);
    }

    public function test_makeups_dont_stretch_the_day_and_nothing_to_read_falls_back(): void
    {
        $this->day('BSSE - B35 V-A-Mor', self::MORNING, 'Tuesday');
        $target = $this->day('BSSE - B34 VI-A-Mor', [['08:00', '08:50']], 'Monday');
        MakeupClass::create(['course_id' => $this->course->id, 'section_id' => $target->id, 'teacher_id' => $this->teacher->id,
            'room_id' => Room::first()->id, 'day_of_week' => 'Wednesday', 'start_time' => '14:00:00', 'end_time' => '15:30:00', 'status' => 'scheduled']);
        $this->assertSame('12:30:00', collect($this->find($target, 50, 'Monday'))->last()['start_time']);

        // a department with no classes at all: the old fixed times, 08:00 to 15:00, closing 16:30
        $alone = Section::factory()->create(['name' => 'BSSE - B40 I-A-Mor', 'department_id' => Department::factory()->create()->id, 'student_count' => 40]);
        Room::factory()->create(['capacity' => 60, 'department_id' => $alone->department_id]);
        $starts = array_column($this->find($alone, 60, 'Monday'), 'start_time');
        $this->assertSame('08:00:00', $starts[0]);
        $this->assertSame('15:00:00', end($starts));
    }

    /** A section with these classes on one day (no room, another teacher, so they block only the section). */
    private function day(string $name, array $periods, string $day): Section
    {
        $section = Section::factory()->create(['name' => $name, 'department_id' => $this->se->id, 'student_count' => 40]);
        $teacher = Teacher::factory()->create(['department_id' => $this->se->id]);
        foreach ($periods as [$from, $to]) {
            TimetableEntry::factory()->create(['section_id' => $section->id, 'course_id' => $this->course->id, 'teacher_id' => $teacher->id,
                'room_id' => null, 'day_of_week' => $day, 'start_time' => "$from:00", 'end_time' => "$to:00"]);
        }

        return $section;
    }

    private function find(Section $section, int $minutes, string $day): array
    {
        return $this->postJson('/api/makeup/find-slots', ['section_id' => $section->id, 'teacher_id' => $this->teacher->id,
            'course_id' => $this->course->id, 'duration_minutes' => $minutes, 'days' => [$day]])->assertOk()->json();
    }
}

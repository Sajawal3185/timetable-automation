<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Department;
use App\Models\Room;
use App\Models\Section;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Support\TinyPdf;
use Tests\Support\Workbooks;
use Tests\TestCase;

/** POST /api/departments/{id}/import/{kind}: a department's lists from a file (decided 3 Dec). */
class DepartmentImportTest extends TestCase
{
    private Department $se;

    private Department $cs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->se = Department::factory()->create(['name' => 'Software Engineering', 'code' => 'SE']);
        $this->cs = Department::factory()->create(['name' => 'Computer Science', 'code' => 'CS']);
    }

    private function send(string $kind, string $csv, array $fields = [], ?Department $dept = null, string $name = 'list.csv'): TestResponse
    {
        return $this->post('/api/departments/'.($dept ?? $this->se)->id."/import/$kind",
            ['dry_run' => 'false', ...$fields, 'file' => UploadedFile::fake()->createWithContent($name, $csv)],
            ['Accept' => 'application/json']);
    }

    private function asCoordinator(?Department $dept = null): User
    {
        return $this->asRole('coordinator', ['department_id' => ($dept ?? $this->se)->id]);
    }

    // ------------------------------------------------------------ who and what

    public function test_only_the_departments_hod_coordinator_or_an_admin(): void
    {
        $csv = "Section,Students\nBSSE-5A,45\n";
        foreach (['student', 'teacher'] as $role) {
            $this->asRole($role, ['department_id' => $this->se->id]);
            $this->send('sections', $csv)->assertForbidden();
        }
        foreach (['hod', 'coordinator'] as $role) {
            $this->asRole($role, ['department_id' => $this->cs->id]);
            $this->send('sections', $csv)->assertForbidden()
                ->assertExactJson(['detail' => "You can only manage your own department's data"]);
        }
        $this->asRole('hod', ['department_id' => $this->se->id]);
        $this->send('sections', $csv)->assertOk();
        $this->asRole('admin');
        $this->send('sections', $csv, dept: $this->cs)->assertOk();
        $this->send('sections', $csv, dept: Department::make(['id' => 999]))->assertNotFound();
        $this->post("/api/departments/{$this->se->id}/import/students", [], ['Accept' => 'application/json'])->assertNotFound();
    }

    public function test_bad_files(): void
    {
        $this->asCoordinator();

        $this->send('rooms', 'abc', name: 'x.docx')->assertStatus(400)->assertExactJson(['detail' => 'Upload an .xlsx, .csv or .pdf file']);
        $this->send('rooms', '', name: 'x.csv')->assertStatus(400)->assertExactJson(['detail' => 'Uploaded file is empty']);
        $this->send('rooms', 'not a workbook', name: 'x.xlsx')->assertStatus(400);
        $this->send('rooms', "a,b\n1,2\n", ['dry_run' => 'maybe'])->assertStatus(422);
        $this->send('rooms', "Something,Else\n1,2\n")->assertOk()->assertJsonPath('rows_read', 0)
            ->assertJsonPath('issues.0.message', 'No header row found: near the top, a row needs a column called "room"');
    }

    // ------------------------------------------------------------ dry run

    public function test_a_dry_run_reports_and_saves_nothing(): void
    {
        $this->asCoordinator();

        $r = $this->send('courses', "Course Code,Course Title,Credit Hours,Lab\nSE-311,Software Design,3,no\nSE-313,OS Lab,1,yes\n",
            ['dry_run' => 'true'])->assertOk();
        $this->assertSame([true, 2, 2, 0], [$r->json('dry_run'), $r->json('rows_read'), $r->json('created'), Course::count()]);
        $this->assertSame(['code' => 'SE-311', 'title' => 'Software Design', 'credit_hours' => '3', 'is_lab' => 'no'], $r->json('preview.0'));
        // the default is a dry run too
        $this->post("/api/departments/{$this->se->id}/import/courses",
            ['file' => UploadedFile::fake()->createWithContent('c.csv', "Code,Title\nSE-1,A\n")], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('dry_run', true);
        $this->assertSame(0, Course::count());
    }

    // ------------------------------------------------------------ each kind

    public function test_courses_are_added_then_updated_never_cleared(): void
    {
        $this->asCoordinator();

        $this->send('courses', "Code,Title,Credits,Lab\nSE-311,Software Design,3,no\nse-313,OS Lab,1,yes\n")
            ->assertOk()->assertJsonPath('created', 2);
        $r = $this->send('courses', "Code,Title,Credits\nSE-311,Software Design and Architecture,\nSE-313,OS Lab,1\n")->assertOk();
        $this->assertSame([0, 1, 1], [$r->json('created'), $r->json('updated'), $r->json('unchanged')]);

        $course = Course::where('code', 'SE-311')->first();
        $this->assertSame(['Software Design and Architecture', 3, false, $this->se->id],
            [$course->title, $course->credit_hours, $course->is_lab, $course->department_id]);   // empty credits kept 3
        $this->assertTrue(Course::where('code', 'se-313')->value('is_lab'));
    }

    public function test_sections_with_student_counts(): void
    {
        $this->asCoordinator();

        $r = $this->send('sections', "Section,Semester,Strength\nBSSE-5A,5,45\nBSSE-5B,5,0\nBSSE-5C,13,30\nBSSE-5A,5,46\n")->assertOk();
        $this->assertSame(1, $r->json('created'));
        $this->assertSame([
            ['row' => 3, 'message' => 'student count should be a whole number from 1 to 1000'],
            ['row' => 4, 'message' => 'semester should be a whole number from 1 to 12'],
            ['row' => 5, 'message' => 'Same section as row 2: skipped'],
        ], array_map(fn ($i) => ['row' => $i['row'], 'message' => $i['message']], $r->json('issues')));
        $this->assertSame([45, 5], [Section::first()->student_count, Section::first()->semester]);
    }

    public function test_teachers_get_their_email_and_accounts_are_linked(): void
    {
        $signedUp = User::factory()->teacher()->create(['email' => 'ahmed.raza@numl.edu.pk', 'department_id' => $this->se->id]);
        Teacher::factory()->create(['name' => 'Dr. Usman Ali', 'department_id' => $this->cs->id]);
        $imported = Teacher::factory()->create(['name' => 'Mr. Bilal Ahmed', 'department_id' => null]);   // no department yet
        $this->asCoordinator();

        $r = $this->send('teachers', "Teacher Name,Email\n"
            ."Dr. Ahmed Raza,Ahmed.Raza@numl.edu.pk\n"   // has an account: linked now
            ."Mr. Bilal Ahmed,bilal@numl.edu.pk\n"       // imported earlier: gets the department and email
            ."Ms. Sara Khan,\n"                          // no email: a record only
            ."Dr. Usman Ali,usman@numl.edu.pk\n"         // on CS's list
            ."Mr. Zain,zain@gmail.com\n")->assertOk();

        $this->assertSame([2, 1, 1], [$r->json('created'), $r->json('updated'), $r->json('linked')]);
        $this->assertSame(['Dr. Usman Ali is on CS\'s list; ask an admin to move them', 'email should be a NUML staff email (name@numl.edu.pk)'],
            array_column($r->json('issues'), 'message'));
        $this->assertSame($signedUp->id, Teacher::where('name', 'Dr. Ahmed Raza')->value('user_id'));
        $this->assertSame([$this->se->id, 'bilal@numl.edu.pk'], [$imported->fresh()->department_id, $imported->fresh()->email]);

        // one record per email
        $this->send('teachers', "Name,Email\nMs. Sara Khan,bilal@numl.edu.pk\n")->assertOk()
            ->assertJsonPath('issues.0.message', 'bilal@numl.edu.pk is already the email of Mr. Bilal Ahmed');
    }

    public function test_rooms_belong_to_the_department(): void
    {
        $shared = Room::factory()->create(['name' => 'LT-1', 'capacity' => 150, 'department_id' => null]);
        Room::factory()->create(['name' => 'CS-LAB', 'department_id' => $this->cs->id]);
        $this->asCoordinator();

        $r = $this->send('rooms', "Room No.,Capacity,Type,Building\nR-101,45,Lecture,Block A\nLab-2,30,Computer Lab,\nLT-1,160,,\nCS-LAB,40,lab,\nR-102,big,,\n")->assertOk();
        $this->assertSame(2, $r->json('created'));
        $this->assertSame([
            'LT-1 is a shared room: only an admin can give it to a department',
            'CS-LAB belongs to CS',
            'capacity should be a whole number from 1 to 1000',
        ], array_column($r->json('issues'), 'message'));
        $this->assertSame(['lecture', 'lab'], [Room::where('name', 'R-101')->value('room_type'), Room::where('name', 'Lab-2')->value('room_type')]);
        $this->assertSame([$this->se->id, 'Block A'], [Room::where('name', 'R-101')->value('department_id'), Room::where('name', 'R-101')->value('building')]);

        // an admin's upload gives a shared room to the department
        $this->asRole('admin');
        $this->send('rooms', "Room,Capacity\nLT-1,160\n")->assertOk()->assertJsonPath('updated', 1);
        $this->assertSame([$this->se->id, 160], [$shared->fresh()->department_id, $shared->fresh()->capacity]);
    }

    public function test_an_excel_file_with_two_sheets_and_a_title_row(): void
    {
        $this->asCoordinator();
        $xlsx = Workbooks::xlsx([
            'Fall 2026' => [['SE department sections', null], ['Section', 'Students'], ['BSSE-5A', 45], [null, null], ['BSSE-5B', 38]],
            'Notes' => [['nothing here']],
        ]);

        $r = $this->send('sections', $xlsx, name: 'sections.xlsx')->assertOk();
        $this->assertSame([2, ['Fall 2026'], ['Notes']], [$r->json('created'), $r->json('sheets_read'), $r->json('sheets_skipped')]);
        $this->assertSame(38, Section::where('name', 'BSSE-5B')->value('student_count'));
    }

    public function test_a_pdf_list_whose_second_page_has_no_header(): void
    {
        $this->asCoordinator();
        $pdf = TinyPdf::make([
            [[50, 750, 'Name'], [250, 750, 'Email'], [50, 730, 'Dr. Ahmed Raza'], [250, 730, 'ahmed.raza@numl.edu.pk']],
            [[50, 750, 'Ms. Sara Khan'], [250, 750, 'sara.khan@numl.edu.pk']],
        ]);

        $r = $this->send('teachers', $pdf, name: 'teachers.pdf')->assertOk();
        $this->assertSame([2, []], [$r->json('created'), $r->json('issues')]);
        $this->assertSame('sara.khan@numl.edu.pk', Teacher::where('name', 'Ms. Sara Khan')->value('email'));
    }

    // ------------------------------------------------------------ rooms and makeups

    public function test_makeups_use_the_sections_department_rooms_and_shared_ones(): void
    {
        $section = Section::factory()->create(['department_id' => $this->se->id, 'student_count' => 30]);
        $course = Course::factory()->create(['department_id' => $this->se->id, 'is_lab' => false]);
        $teacher = Teacher::factory()->create(['department_id' => $this->se->id]);
        $theirs = Room::factory()->create(['name' => 'CS-1', 'capacity' => 40, 'department_id' => $this->cs->id]);
        Room::factory()->create(['name' => 'SE-1', 'capacity' => 40, 'department_id' => $this->se->id]);
        Room::factory()->create(['name' => 'Shared', 'capacity' => 40, 'department_id' => null]);
        $this->asRole('admin');

        $slots = $this->postJson('/api/makeup/find-slots', ['section_id' => $section->id, 'teacher_id' => $teacher->id,
            'course_id' => $course->id, 'days' => ['Monday']])->assertOk()->json();
        $names = collect($slots)->flatMap(fn ($s) => [$s['recommended_room']['room_name'], ...array_column($s['fallback_rooms'], 'room_name')])->unique()->sort()->values()->all();
        $this->assertSame(['SE-1', 'Shared'], $names);

        $this->postJson('/api/makeup', ['course_id' => $course->id, 'section_id' => $section->id, 'teacher_id' => $teacher->id,
            'room_id' => $theirs->id, 'day_of_week' => 'Monday', 'start_time' => '08:00', 'end_time' => '09:00'])->assertStatus(409)
            ->assertExactJson(['detail' => "That room belongs to another department; use one of the section's department's rooms or a shared one"]);
    }
}

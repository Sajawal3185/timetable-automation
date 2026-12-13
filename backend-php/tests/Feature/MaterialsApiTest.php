<?php

namespace Tests\Feature;

use App\Models\LectureMaterial;
use App\Services\FileStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Support\Files;
use Tests\Support\SeedsArchive;
use Tests\TestCase;

/** Port of backend/tests/test_materials_api.py: the lecture material archive. */
class MaterialsApiTest extends TestCase
{
    use SeedsArchive;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArchive();
    }

    /** upload_material(): always sends week1.pdf; a null value leaves that form field out. */
    private function upload(string $who, array $over = []): TestResponse
    {
        $this->actAs($who);
        $data = array_filter([
            'course_id' => $this->c1->id, 'title' => 'Week 1 slides', 'material_type' => 'slides', ...$over,
        ], fn ($value) => $value !== null);

        return $this->post('/api/lecture-materials', [...$data, 'file' => Files::upload('week1.pdf', Files::pdf())], self::JSON);
    }

    private function list(array $params = []): array
    {
        $this->actAs('student');

        return $this->getJson('/api/lecture-materials?'.http_build_query($params))->assertOk()->json();
    }

    public function test_materials_grouped_by_instructor(): void
    {
        // Admin uploads are public at once and filed under the name given.
        $this->upload('admin', ['instructor_name' => 'Dr. Ali']);
        $this->upload('admin', ['title' => 'Week 2 notes', 'material_type' => 'notes', 'instructor_name' => 'Dr. Ali']);
        $this->upload('admin', ['title' => 'My slides', 'instructor_name' => 'Ms. Sara']);
        $this->upload('admin', ['course_id' => $this->c2->id, 'title' => 'Other course']);

        $this->actAs('student');
        $body = $this->getJson("/api/lecture-materials/by-course/{$this->c1->id}")->assertOk()->json();

        $this->assertSame('CS101', $body['course_code']);
        $this->assertSame(
            [['Dr. Ali', 2], ['Ms. Sara', 1]],
            array_map(fn ($g) => [$g['instructor_name'], count($g['materials'])], $body['instructors']),
        );
        $this->getJson('/api/lecture-materials/by-course/999')->assertNotFound()->assertExactJson(['detail' => 'Course not found']);
    }

    public function test_instructor_groups_ignore_case_and_spaces(): void
    {
        $this->upload('admin', ['instructor_name' => 'Dr. Ali']);
        $this->upload('admin', ['title' => 'Again', 'instructor_name' => 'DR. ALI']);   // same person, written differently

        $this->actAs('student');
        $groups = $this->getJson("/api/lecture-materials/by-course/{$this->c1->id}")->json('instructors');

        $this->assertCount(1, $groups);
        // As in Python: the name on the first row in (instructor_name, id) order. Which spelling that
        // is depends on the database collation ("DR. ALI" on SQLite, "Dr. Ali" on case-blind MySQL).
        $first = LectureMaterial::orderBy('instructor_name')->orderBy('id')->value('instructor_name');
        $this->assertSame($first, $groups[0]['instructor_name']);
        $this->assertCount(2, $groups[0]['materials']);
    }

    public function test_term_filter_matches_the_whole_term_only(): void
    {
        $this->upload('admin', ['title' => 'A', 'term' => 'Fall-2025']);
        $this->upload('admin', ['title' => 'B', 'term' => 'Fall_2025']);

        $this->assertSame(['B'], array_column($this->list(['term' => 'fall_2025']), 'title'));   // _ is not a wildcard
        $this->assertSame([], $this->list(['term' => '%']));                                    // % is not a wildcard
    }

    public function test_overlong_browser_content_type_is_dropped(): void
    {
        // content_type is varchar(100); a longer browser-sent type would fail the INSERT on strict MySQL.
        // (A test request re-guesses the type from the file, so call the storage directly.)
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, Files::pdf());
        $long = new UploadedFile($tmp, 'week1.pdf', 'application/'.str_repeat('x', 120), null, true);
        $normal = new UploadedFile($tmp, 'week1.pdf', 'application/pdf', null, true);

        $this->assertNull(FileStorage::save($long, 'lecture_materials', FileStorage::MATERIAL_EXTENSIONS)->contentType);
        $this->assertSame('application/pdf', FileStorage::save($normal, 'lecture_materials', FileStorage::MATERIAL_EXTENSIONS)->contentType);
        @unlink($tmp);
    }

    public function test_material_defaults_instructor_to_uploader_and_filters(): void
    {
        $this->assertSame('Admin', $this->upload('admin')->json('instructor_name'));   // no name given: the uploader's
        $this->assertSame('Dr. Ali', $this->upload('admin', ['title' => 'Slides 2', 'instructor_name' => 'Dr. Ali'])->json('instructor_name'));
        $this->upload('admin', ['title' => 'Notes', 'material_type' => 'notes', 'term' => 'Fall 2025', 'instructor_name' => 'Dr. Other']);

        $this->assertCount(3, $this->list());
        $this->assertSame(['Notes'], array_column($this->list(['material_type' => 'notes']), 'title'));
        $this->assertCount(1, $this->list(['instructor_name' => 'dr. oth']));
        $this->assertCount(1, $this->list(['term' => 'fall 2025']));
        $this->assertCount(1, $this->list(['q' => 'notes']));

        $this->actAs('student');
        $this->getJson('/api/lecture-materials?limit=2')->assertHeader('X-Total-Count', '3');
    }

    public function test_material_permissions_download_delete(): void
    {
        // Students may upload (new in PHP), but must say whose lecture it is; it then waits for review.
        $this->upload('student')->assertStatus(422)
            ->assertExactJson(['detail' => 'instructor_name is required: whose lecture is this?']);
        $this->upload('student', ['instructor_name' => 'Dr. Teacher'])->assertCreated()->assertJsonPath('status', 'pending');
        $materialId = $this->upload('admin')->assertJsonPath('status', 'approved')->json('id');

        $this->actAs('student');
        $this->assertSame(Files::pdf(), $this->get("/api/lecture-materials/$materialId/download")->streamedContent());
        $this->deleteJson("/api/lecture-materials/$materialId")->assertForbidden()
            ->assertExactJson(['detail' => 'Only the uploader or an admin can delete this material']);
        // teachers don't upload lectures here (3 Dec): the Archive is students' and admins'
        foreach (['teacher', 'hod', 'coordinator'] as $staff) {
            $this->upload($staff, ['instructor_name' => 'Dr. Ali'])->assertForbidden();
            $this->get("/api/lecture-materials/$materialId/download")->assertForbidden();
        }
        $this->actAs('admin');
        $this->deleteJson("/api/lecture-materials/$materialId")->assertNoContent();
        $this->actAs('student');
        $this->getJson("/api/lecture-materials/$materialId")->assertNotFound()->assertExactJson(['detail' => 'Material not found']);

        // slides are allowed here (not in exam papers)
        $this->actAs('admin');
        $this->post('/api/lecture-materials', [
            'course_id' => $this->c1->id, 'title' => 'ppt', 'material_type' => 'slides',
            'file' => Files::upload('a.pptx', Files::pptx()),
        ], self::JSON)->assertCreated();
    }

    public function test_material_instructor_name_rule(): void
    {
        // A student must name the instructor; an admin names one, or it is their own name.
        $nameOf = fn (TestResponse $r) => [$r->status(), $r->json('instructor_name')];

        $this->assertSame([201, 'Ms. Sara'], $nameOf($this->upload('student', ['instructor_name' => '  Ms. Sara  '])));   // trimmed
        $this->assertSame(422, $this->upload('student', ['instructor_name' => '   '])->status());                        // blank
        $this->assertSame([201, 'Dr. Ali'], $nameOf($this->upload('admin', ['instructor_name' => 'Dr. Ali'])));
        $this->assertSame([201, 'Admin'], $nameOf($this->upload('admin')));                                               // omitted
        $this->assertSame([201, 'Admin'], $nameOf($this->upload('admin', ['instructor_name' => ''])));
    }
}

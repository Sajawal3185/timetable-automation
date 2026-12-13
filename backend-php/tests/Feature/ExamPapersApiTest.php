<?php

namespace Tests\Feature;

use App\Services\FileStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Files;
use Tests\Support\SeedsArchive;
use Tests\TestCase;

/** Port of backend/tests/test_exams_api.py: upload, search, download, delete, file safety. */
class ExamPapersApiTest extends TestCase
{
    use SeedsArchive;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArchive();
    }

    /** upload_paper(): a null value leaves that form field out. */
    private function upload(string $who, array $over = [], ?UploadedFile $file = null): TestResponse
    {
        $this->actAs($who);
        $data = array_filter([
            'course_id' => $this->c1->id, 'title' => 'CS101 Midterm', 'term' => 'Fall 2025',
            'exam_type' => 'midterm', 'year' => 2025, 'instructor_name' => 'Dr. Ali', ...$over,
        ], fn ($value) => $value !== null);

        return $this->post('/api/exam-papers', [...$data, 'file' => $file ?? Files::upload('paper.pdf', Files::pdf())], self::JSON);
    }

    /** The smallest valid form, with the file of your choice. */
    private function bare(string $who, UploadedFile $file): TestResponse
    {
        $this->actAs($who);

        return $this->post('/api/exam-papers', [
            'course_id' => $this->c1->id, 'title' => 't', 'term' => 'Fall 2025', 'exam_type' => 'final', 'file' => $file,
        ], self::JSON);
    }

    private function search(array $params = []): array
    {
        $this->actAs('student');

        return $this->getJson('/api/exam-papers?'.http_build_query($params))->assertOk()->json();
    }

    public function test_exam_upload_permissions_and_validation(): void
    {
        // Students may upload (new in PHP); theirs waits for review (UploadReviewTest has the rest).
        $this->upload('student')->assertCreated()->assertJsonPath('status', 'pending');
        // The Archive is for students and admins (decided 3 Dec): staff can't even read it.
        foreach (['teacher', 'hod', 'coordinator'] as $staff) {
            $this->upload($staff)->assertForbidden();
            $this->getJson('/api/exam-papers')->assertForbidden();
        }
        $this->upload('admin', ['course_id' => 999])->assertNotFound()->assertExactJson(['detail' => 'Course not found']);
        $this->upload('admin', ['exam_type' => 'bogus'])->assertStatus(422);

        $this->bare('admin', Files::upload('evil.exe', Files::pdf()))->assertStatus(400)
            ->assertExactJson(['detail' => "File type .exe not allowed. Allowed: ['.doc', '.docx', '.jpeg', '.jpg', '.pdf', '.png']"]);
        $this->bare('admin', Files::upload('paper.pdf', ''))->assertStatus(400)
            ->assertExactJson(['detail' => 'Uploaded file is empty']);
    }

    public function test_exam_upload_download_roundtrip(): void
    {
        $response = $this->upload('admin')->assertCreated();
        $paper = $response->json();

        $this->assertSame('paper.pdf', $paper['original_filename']);
        $this->assertSame(strlen(Files::pdf()), $paper['file_size']);
        $this->assertArrayNotHasKey('file_path', $paper);   // server paths are never exposed

        $this->actAs('student');
        $download = $this->get("/api/exam-papers/{$paper['id']}/download")->assertOk();
        $this->assertSame(Files::pdf(), $download->streamedContent());

        $stored = Storage::disk('local')->allFiles('exam_papers');
        $this->assertCount(1, $stored);
        $this->assertNotSame('paper.pdf', basename($stored[0]));   // random name on disk
    }

    public function test_hostile_filename_cannot_escape_upload_folder(): void
    {
        $response = $this->bare('admin', Files::upload('../../etc/passwd.pdf', Files::pdf()))->assertCreated();

        $this->assertSame('passwd.pdf', $response->json('original_filename'));
        foreach (Storage::disk('local')->allFiles() as $path) {
            $this->assertStringStartsWith('exam_papers/', $path);
        }
    }

    public function test_exam_search_and_filters(): void
    {
        $this->upload('admin');
        $this->upload('admin', ['title' => 'CS101 Final', 'exam_type' => 'final', 'term' => 'Spring 2025', 'year' => 2025]);
        $this->upload('admin', ['course_id' => $this->c2->id, 'title' => 'Design Quiz 1', 'exam_type' => 'quiz', 'year' => 2024, 'instructor_name' => 'Ms. Sara']);

        $titles = fn (array $rows) => array_column($rows, 'title');

        $this->assertCount(3, $this->search());
        $this->assertCount(2, $this->search(['course_id' => $this->c1->id]));
        $this->assertSame(['CS101 Final'], $titles($this->search(['exam_type' => 'final'])));
        $this->assertCount(2, $this->search(['term' => 'fall 2025']));                  // case-insensitive
        $this->assertSame(['Design Quiz 1'], $titles($this->search(['year' => 2024])));
        $this->assertSame(['Design Quiz 1'], $titles($this->search(['q' => 'sara'])));
        $this->assertCount(1, $this->search(['q' => 'SE201']));                          // matches course code
        $this->assertCount(1, $this->search(['limit' => 1]));
        $this->assertCount(1, $this->search(['skip' => 2]));

        // X-Total-Count is the count before skip/limit
        $this->actAs('student');
        $this->getJson('/api/exam-papers?limit=1')->assertHeader('X-Total-Count', '3');
        // newest year first, then newest upload
        $this->assertSame(['CS101 Final', 'CS101 Midterm', 'Design Quiz 1'], $titles($this->search()));
    }

    public function test_search_treats_percent_and_underscore_as_plain_characters(): void
    {
        $this->upload('admin', ['title' => '100% sure']);
        $this->upload('admin', ['title' => 'Other']);

        $this->assertCount(1, $this->search(['q' => '%']));
        $this->assertCount(0, $this->search(['q' => '_']));
    }

    public function test_exam_delete_rules_and_file_cleanup(): void
    {
        $paperId = $this->upload('admin')->json('id');

        foreach (['student', 'student2'] as $who) {
            $this->actAs($who);
            $this->deleteJson("/api/exam-papers/$paperId")->assertForbidden()
                ->assertExactJson(['detail' => 'Only the uploader or an admin can delete this paper']);
        }
        $this->assertNotEmpty(Storage::disk('local')->allFiles('exam_papers'));

        $this->actAs('hod');   // the Archive is students' and admins' (3 Dec)
        $this->deleteJson("/api/exam-papers/$paperId")->assertForbidden();
        $this->actAs('admin');
        $this->deleteJson("/api/exam-papers/$paperId")->assertNoContent();
        $this->assertSame([], Storage::disk('local')->allFiles('exam_papers'));

        $this->actAs('student');
        $this->getJson("/api/exam-papers/$paperId")->assertNotFound()->assertExactJson(['detail' => 'Exam paper not found']);
    }

    public function test_uploader_can_delete_own_paper(): void
    {
        $paperId = $this->upload('student')->json('id');   // pending: still theirs to delete

        $this->actAs('student');
        $this->deleteJson("/api/exam-papers/$paperId")->assertNoContent();
    }

    public function test_upload_size_limit(): void
    {
        config()->set('timetable.uploads.max_mb', 1);   // Python: monkeypatch.setenv("MAX_UPLOAD_MB", "1")
        // a real PDF start, so only the size is wrong
        $big = Files::upload('paper.pdf', Files::pdf().str_repeat('x', 1024 * 1024 + 10));

        $this->bare('student', $big)->assertStatus(413)->assertExactJson(['detail' => 'File too large (max 1 MB)']);
        $this->assertSame([], Storage::disk('local')->allFiles('exam_papers'));
    }

    public function test_file_refused_by_php_gives_413_or_400_not_500(): void
    {
        // What PHP hands over when the file broke upload_max_filesize, or arrived only partly.
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, Files::pdf());
        $tooBig = new UploadedFile($tmp, 'paper.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE, true);
        $partial = new UploadedFile($tmp, 'paper.pdf', 'application/pdf', UPLOAD_ERR_PARTIAL, true);

        // Through the API Laravel's 'file' rule already answers 422; FileStorage's own guard
        // (413 / 400) protects any other caller, so check it directly too.
        $this->bare('student', $tooBig)->assertStatus(422);
        foreach ([[$tooBig, 413], [$partial, 400]] as [$file, $status]) {
            try {
                FileStorage::save($file, 'exam_papers', FileStorage::PAPER_EXTENSIONS);
                $this->fail('save() accepted a file PHP refused');
            } catch (HttpException $e) {
                $this->assertSame($status, $e->getStatusCode());
            }
        }
        $this->assertSame([], Storage::disk('local')->allFiles('exam_papers'));
        @unlink($tmp);
    }

    public function test_exam_instructor_name_rule(): void
    {
        // A student names the instructor or leaves it empty (never themselves);
        // an admin names one, or it is their own name.
        $nameOf = fn (TestResponse $r) => [$r->status(), $r->json('instructor_name')];

        $this->assertSame([201, 'Ms. Sara'], $nameOf($this->upload('student', ['instructor_name' => '  Ms. Sara  '])));   // trimmed
        $this->assertSame([201, null], $nameOf($this->upload('student', ['instructor_name' => '   '])));                 // blank
        $this->assertSame([201, null], $nameOf($this->upload('student', ['instructor_name' => null])));                  // omitted
        $this->assertSame([201, 'Dr. Ali'], $nameOf($this->upload('admin', ['instructor_name' => 'Dr. Ali'])));
        $this->assertSame([201, 'Admin'], $nameOf($this->upload('admin', ['instructor_name' => ''])));
    }

    public function test_exam_search_finds_paper_by_given_instructor(): void
    {
        $this->upload('admin', ['instructor_name' => 'Ms. Sara']);

        $this->assertSame(['Ms. Sara'], array_column($this->search(['q' => 'sara']), 'instructor_name'));
    }
}

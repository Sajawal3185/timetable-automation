<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Department;
use App\Models\ExamPaper;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\Files;
use Tests\Support\SeedsArchive;
use Tests\TestCase;

/**
 * Student uploads and their review (new in PHP): a student's upload waits as
 * "pending" until one HOD of the course's department or an admin approves it
 * (decision D1); an unlinked teacher's waits too (D2). Only approved rows are public.
 */
class UploadReviewTest extends TestCase
{
    use SeedsArchive;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArchive();   // c1, c2 in SE; hod is SE's HOD; teachers are linked
    }

    private function paper(string $who, array $over = []): TestResponse
    {
        $this->actAs($who);

        return $this->post('/api/exam-papers', [
            'course_id' => $this->c1->id, 'title' => 'CS101 Midterm', 'term' => 'Fall 2025', 'exam_type' => 'midterm',
            'file' => Files::upload('paper.pdf', Files::pdf()), ...$over,
        ], self::JSON);
    }

    private function material(string $who, array $over = []): TestResponse
    {
        $this->actAs($who);

        return $this->post('/api/lecture-materials', [
            'course_id' => $this->c1->id, 'title' => 'Week 1', 'material_type' => 'slides', 'instructor_name' => 'Dr. Teacher',
            'file' => Files::upload('week1.pdf', Files::pdf()), ...$over,
        ], self::JSON);
    }

    private function titles(string $who, string $url): array
    {
        $this->actAs($who);

        return array_column($this->getJson($url)->assertOk()->json(), 'title');
    }

    // ------------------------------------------------------------ who uploads as pending

    public function test_a_students_upload_waits_and_is_hidden_from_others(): void
    {
        $paper = $this->paper('student', ['title' => 'Student paper'])->assertCreated()
            ->assertJsonPath('status', 'pending')->assertJsonPath('instructor_name', null)->json();
        $this->paper('teacher', ['title' => 'Teacher paper'])->assertCreated()->assertJsonPath('status', 'approved');

        // public list: approved only, for everyone (the uploader too)
        $this->assertSame(['Teacher paper'], $this->titles('student', '/api/exam-papers'));
        $this->assertSame(['Teacher paper'], $this->titles('admin', '/api/exam-papers'));

        // anyone else: as if it did not exist
        $other = User::factory()->role('student')->create();
        $this->asUser($other);
        $this->getJson("/api/exam-papers/{$paper['id']}")->assertNotFound()->assertExactJson(['detail' => 'Exam paper not found']);
        $this->get("/api/exam-papers/{$paper['id']}/download", self::JSON)->assertNotFound();
        $this->actAs('teacher');
        $this->getJson("/api/exam-papers/{$paper['id']}")->assertNotFound();

        // the uploader and the reviewers can open it
        $this->actAs('student');
        $this->getJson("/api/exam-papers/{$paper['id']}")->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(Files::pdf(), $this->get("/api/exam-papers/{$paper['id']}/download")->streamedContent());
        $this->assertSame(['Student paper'], $this->titles('student', '/api/exam-papers?mine=true'));
        $this->actAs('hod');
        $this->getJson("/api/exam-papers/{$paper['id']}")->assertOk();
    }

    public function test_who_uploads_straight_to_public(): void
    {
        $unlinked = User::factory()->role('teacher')->create(['name' => 'New Teacher']);   // D2
        $this->asUser($unlinked);
        $this->post('/api/exam-papers', ['course_id' => $this->c1->id, 'title' => 't', 'term' => 'Fall 2025', 'exam_type' => 'final',
            'file' => Files::upload('p.pdf', Files::pdf())], self::JSON)->assertCreated()->assertJsonPath('status', 'pending');

        foreach (['teacher', 'hod', 'admin'] as $who) {
            $this->paper($who)->assertCreated()->assertJsonPath('status', 'approved');
        }
        $this->material('student')->assertCreated()->assertJsonPath('status', 'pending');
        $this->material('teacher')->assertCreated()->assertJsonPath('status', 'approved');
    }

    public function test_rows_from_before_the_feature_are_approved(): void
    {
        $this->paper('teacher');
        $id = ExamPaper::first()->id;
        ExamPaper::whereKey($id)->update(['status' => ExamPaper::APPROVED]);   // what the column default gives old rows

        $this->assertSame('approved', ExamPaper::find($id)->status);
        $this->assertCount(1, $this->titles('student', '/api/exam-papers'));
    }

    // ------------------------------------------------------------ reviewing

    public function test_the_departments_hod_approves_and_the_student_is_told(): void
    {
        $id = $this->paper('student', ['title' => 'Student paper'])->json('id');

        // the reviewers were told: every admin and the course department's HOD (not other HODs)
        $otherHod = User::factory()->role('hod')->create(['department_id' => Department::factory()->create()->id]);
        $told = Notification::where('type', 'upload_pending')->pluck('user_id')->sort()->values()->all();
        $this->assertSame(collect([$this->people['admin']->id, $this->people['hod']->id])->sort()->values()->all(), $told);
        $this->assertStringContainsString('"Student paper" (CS101) by Student', Notification::where('type', 'upload_pending')->first()->message);

        $this->actAs('teacher');
        $this->postJson("/api/exam-papers/$id/approve")->assertForbidden();
        $this->asUser($otherHod);
        $this->postJson("/api/exam-papers/$id/approve")->assertForbidden()
            ->assertExactJson(['detail' => "Only an admin or the course department's HOD can review this exam paper"]);

        $this->actAs('hod');
        $this->postJson("/api/exam-papers/$id/approve")->assertOk()
            ->assertJsonPath('status', 'approved')->assertJsonPath('review_note', null);
        $this->assertNotNull(ExamPaper::find($id)->reviewed_at);
        $this->assertSame($this->people['hod']->id, ExamPaper::find($id)->reviewed_by);
        $this->postJson("/api/exam-papers/$id/approve")->assertStatus(409)->assertExactJson(['detail' => 'This exam paper is already approved']);

        $this->assertSame(['Student paper'], $this->titles('teacher2', '/api/exam-papers'));   // now public
        $note = Notification::where('user_id', $this->people['student']->id)->sole();
        $this->assertSame(['upload_approved', $id], [$note->type, $note->related_id]);
        $this->assertSame('Your exam paper "Student paper" was approved and is now public.', $note->message);
    }

    public function test_reject_with_a_reason_then_approve_later(): void
    {
        $id = $this->material('student', ['title' => 'Blurry slides'])->json('id');

        $this->actAs('admin');
        $this->postJson("/api/lecture-materials/$id/reject", ['note' => str_repeat('x', 301)])->assertStatus(422);
        $this->postJson("/api/lecture-materials/$id/reject", ['note' => '  Pages 3-5 are unreadable. '])->assertOk()
            ->assertJsonPath('status', 'rejected')->assertJsonPath('review_note', 'Pages 3-5 are unreadable.');
        $this->postJson("/api/lecture-materials/$id/reject")->assertStatus(409);

        $told = Notification::where('user_id', $this->people['student']->id)->sole();
        $this->assertSame('upload_rejected', $told->type);
        $this->assertSame('Your lecture material "Blurry slides" was not approved. Reason: Pages 3-5 are unreadable.', $told->message);

        // still hidden, but the student sees why
        $this->assertSame([], $this->titles('teacher', '/api/lecture-materials'));
        $this->actAs('student');
        $mine = $this->getJson('/api/lecture-materials?mine=true')->json();
        $this->assertSame(['rejected', 'Pages 3-5 are unreadable.'], [$mine[0]['status'], $mine[0]['review_note']]);

        // a rejected upload can still be approved (a second look)
        $this->actAs('admin');
        $this->postJson("/api/lecture-materials/$id/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(['Blurry slides'], $this->titles('teacher', '/api/lecture-materials'));
    }

    public function test_review_queue_by_role(): void
    {
        $this->paper('student', ['title' => 'SE paper']);
        $cs = Department::factory()->create(['code' => 'CS']);
        $csCourse = Course::factory()->create(['code' => 'CS200', 'department_id' => $cs->id]);
        $this->paper('student', ['title' => 'CS paper', 'course_id' => $csCourse->id]);

        $this->assertSame(['CS paper', 'SE paper'], $this->titles('admin', '/api/exam-papers?status=pending'));
        $this->assertSame(['SE paper'], $this->titles('hod', '/api/exam-papers?status=pending'));   // own department only
        foreach (['student', 'teacher'] as $who) {
            $this->actAs($who);
            $this->getJson('/api/exam-papers?status=pending')->assertForbidden()
                ->assertExactJson(['detail' => 'Only an HOD or admin can see uploads waiting for review']);
        }
        $this->actAs('admin');
        $this->getJson('/api/exam-papers?status=bogus')->assertStatus(422);
        $this->assertSame(['CS paper', 'SE paper'], $this->titles('student', '/api/exam-papers?mine=true&status=pending'));   // newest first
    }

    public function test_by_course_shows_approved_materials_only(): void
    {
        $this->material('student', ['title' => 'Pending one']);
        $this->material('teacher', ['title' => 'Approved one']);

        $this->actAs('student');
        $groups = $this->getJson("/api/lecture-materials/by-course/{$this->c1->id}")->assertOk()->json('instructors');
        $this->assertSame(['Approved one'], array_column($groups[0]['materials'], 'title'));
        $this->assertCount(1, $groups);
    }

    public function test_the_uploader_can_withdraw_a_pending_upload(): void
    {
        $id = $this->paper('student')->json('id');

        $this->actAs('student');
        $this->deleteJson("/api/exam-papers/$id")->assertNoContent();
        $this->assertSame([], Storage::disk('local')->allFiles('exam_papers'));
    }

    public function test_students_have_an_upload_limit(): void
    {
        $this->paper('teacher')->assertCreated();   // first, so a counter keyed wrongly would show
        for ($i = 0; $i < 30; $i++) {
            $this->paper('student', ['title' => "p$i"])->assertCreated()->assertHeader('X-RateLimit-Limit', '30');
        }
        $this->paper('student')->assertStatus(429);
        // per account, not per address (all these requests share one): staff get 200 an hour
        $this->paper('teacher')->assertCreated()->assertHeader('X-RateLimit-Limit', '200')->assertHeader('X-RateLimit-Remaining', '198');
    }
}

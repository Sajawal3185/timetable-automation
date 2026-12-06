<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Department;
use App\Models\ExamPaper;
use App\Models\LectureMaterial;
use App\Models\Notification;
use App\Models\User;
use App\Services\UploadReview;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Files;
use Tests\Support\SeedsArchive;
use Tests\TestCase;

/**
 * Student uploads and their review (new in PHP): a student's upload waits as
 * "pending" until an admin approves it (decision D1; HODs reviewed too until the
 * Archive became admin-run on 1 Dec); an admin's is public at once. Since 3 Dec
 * the Archive is for students and admins only: staff can't upload or read it.
 * Only approved rows are public.
 */
class UploadReviewTest extends TestCase
{
    use SeedsArchive;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArchive();   // c1, c2 in SE; two students; staff accounts to be refused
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
        $this->paper('admin', ['title' => 'Admin paper'])->assertCreated()->assertJsonPath('status', 'approved');

        // public list: approved only, for everyone (the uploader too)
        $this->assertSame(['Admin paper'], $this->titles('student', '/api/exam-papers'));
        $this->assertSame(['Admin paper'], $this->titles('admin', '/api/exam-papers'));

        // another student: as if it did not exist
        $this->actAs('student2');
        $this->getJson("/api/exam-papers/{$paper['id']}")->assertNotFound()->assertExactJson(['detail' => 'Exam paper not found']);
        $this->get("/api/exam-papers/{$paper['id']}/download", self::JSON)->assertNotFound();
        // staff: no Archive at all (3 Dec)
        foreach (['teacher', 'hod', 'coordinator'] as $staff) {
            $this->actAs($staff);
            $this->getJson("/api/exam-papers/{$paper['id']}")->assertForbidden();
        }

        // the uploader and the admins can open it
        $this->actAs('student');
        $this->getJson("/api/exam-papers/{$paper['id']}")->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(Files::pdf(), $this->get("/api/exam-papers/{$paper['id']}/download")->streamedContent());
        $this->assertSame(['Student paper'], $this->titles('student', '/api/exam-papers?mine=true'));
        $this->actAs('admin');
        $this->getJson("/api/exam-papers/{$paper['id']}")->assertOk();
    }

    public function test_who_uploads_straight_to_public(): void
    {
        // only an admin's upload skips review
        $this->paper('admin')->assertCreated()->assertJsonPath('status', 'approved');
        $this->paper('student')->assertCreated()->assertJsonPath('status', 'pending');
        $this->material('student')->assertCreated()->assertJsonPath('status', 'pending');
        $this->material('admin')->assertCreated()->assertJsonPath('status', 'approved');

        // teachers don't upload lectures or papers here (decided 3 Dec), nor do HODs or coordinators
        foreach (['teacher', 'hod', 'coordinator'] as $staff) {
            $this->paper($staff)->assertForbidden()->assertExactJson(['detail' => Roles::DENIED]);
            $this->material($staff)->assertForbidden();
        }
        $this->assertSame(4, ExamPaper::count() + LectureMaterial::count());
    }

    public function test_rows_from_before_the_feature_are_approved(): void
    {
        // a row written the old way, without the status column: the column default decides
        $id = DB::table('exam_papers')->insertGetId([
            'course_id' => $this->c1->id, 'title' => 'Old paper', 'term' => 'Fall 2024', 'exam_type' => 'final',
            'file_path' => 'exam_papers/old.pdf', 'original_filename' => 'old.pdf', 'content_type' => 'application/pdf',
            'file_size' => 10, 'uploaded_by' => $this->people['admin']->id, 'created_at' => now(),
        ]);

        $this->assertSame('approved', ExamPaper::find($id)->status);
        $this->assertSame(['Old paper'], $this->titles('student', '/api/exam-papers'));
    }

    // ------------------------------------------------------------ reviewing

    public function test_an_admin_approves_and_the_student_is_told(): void
    {
        $id = $this->paper('student', ['title' => 'Student paper'])->json('id');

        // the reviewers were told: every admin, and no HOD (not even the course department's)
        $told = Notification::where('type', 'upload_pending')->pluck('user_id')->all();
        $this->assertSame([$this->people['admin']->id], $told);
        $this->assertStringContainsString('"Student paper" (CS101) by Student', Notification::where('type', 'upload_pending')->first()->message);

        foreach (['student', 'teacher', 'hod'] as $who) {   // the course department's HOD too
            $this->actAs($who);
            $this->postJson("/api/exam-papers/$id/approve")->assertForbidden()->assertExactJson(['detail' => Roles::DENIED]);
            $this->postJson("/api/exam-papers/$id/reject")->assertForbidden()->assertExactJson(['detail' => Roles::DENIED]);
        }

        $this->actAs('admin');
        $this->postJson("/api/exam-papers/$id/approve")->assertOk()
            ->assertJsonPath('status', 'approved')->assertJsonPath('review_note', null);
        $this->assertNotNull(ExamPaper::find($id)->reviewed_at);
        $this->assertSame($this->people['admin']->id, ExamPaper::find($id)->reviewed_by);
        $this->postJson("/api/exam-papers/$id/approve")->assertStatus(409)->assertExactJson(['detail' => 'This exam paper is already approved']);

        $this->assertSame(['Student paper'], $this->titles('student2', '/api/exam-papers'));   // now public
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
        $this->assertSame([], $this->titles('student2', '/api/lecture-materials'));
        $this->actAs('student');
        $mine = $this->getJson('/api/lecture-materials?mine=true')->json();
        $this->assertSame(['rejected', 'Pages 3-5 are unreadable.'], [$mine[0]['status'], $mine[0]['review_note']]);

        // a rejected upload can still be approved (a second look)
        $this->actAs('admin');
        $this->postJson("/api/lecture-materials/$id/approve")->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame(['Blurry slides'], $this->titles('student2', '/api/lecture-materials'));
    }

    public function test_review_queue_by_role(): void
    {
        $this->paper('student', ['title' => 'SE paper']);
        $cs = Department::factory()->create(['code' => 'CS']);
        $csCourse = Course::factory()->create(['code' => 'CS200', 'department_id' => $cs->id]);
        $this->paper('student', ['title' => 'CS paper', 'course_id' => $csCourse->id]);

        $this->assertSame(['CS paper', 'SE paper'], $this->titles('admin', '/api/exam-papers?status=pending'));
        $this->actAs('student');
        $this->getJson('/api/exam-papers?status=pending')->assertForbidden()
            ->assertExactJson(['detail' => 'Only an admin can see uploads waiting for review']);
        foreach (['teacher', 'hod'] as $staff) {   // no Archive at all
            $this->actAs($staff);
            $this->getJson('/api/exam-papers?status=pending')->assertForbidden()->assertExactJson(['detail' => Roles::DENIED]);
        }
        $this->actAs('admin');
        $this->getJson('/api/exam-papers?status=bogus')->assertStatus(422);
        $this->assertSame(['CS paper', 'SE paper'], $this->titles('student', '/api/exam-papers?mine=true&status=pending'));   // newest first
    }

    public function test_by_course_shows_approved_materials_only(): void
    {
        $this->material('student', ['title' => 'Pending one']);
        $this->material('admin', ['title' => 'Approved one']);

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
        $this->paper('admin')->assertCreated();   // first, so a counter keyed wrongly would show
        for ($i = 0; $i < 30; $i++) {
            $this->paper('student', ['title' => "p$i"])->assertCreated()->assertHeader('X-RateLimit-Limit', '30');
        }
        $this->paper('student')->assertStatus(429);
        // per account, not per address (all these requests share one): admins get 200 an hour
        $this->paper('admin')->assertCreated()->assertHeader('X-RateLimit-Limit', '200')->assertHeader('X-RateLimit-Remaining', '198');
        $this->paper('student2')->assertCreated()->assertHeader('X-RateLimit-Remaining', '29');
    }

    // ------------------------------------------------------------ added after review (#126)

    public function test_others_cannot_open_or_delete_a_pending_upload(): void
    {
        $id = $this->paper('student')->json('id');

        $this->actAs('student2');
        $this->getJson("/api/exam-papers/$id")->assertNotFound();
        $this->get("/api/exam-papers/$id/download", self::JSON)->assertNotFound();
        $this->deleteJson("/api/exam-papers/$id")->assertNotFound();   // not 403: it does not exist for them
        $this->actAs('hod');   // the course department's own HOD: no Archive at all
        $this->deleteJson("/api/exam-papers/$id")->assertForbidden();
        $this->assertNotNull(ExamPaper::find($id));

        // an approved one: another student still may not delete it, an admin may
        $this->actAs('admin');
        $this->postJson("/api/exam-papers/$id/approve")->assertOk();
        $this->actAs('student2');
        $this->deleteJson("/api/exam-papers/$id")->assertForbidden();
        $this->actAs('admin');
        $this->deleteJson("/api/exam-papers/$id")->assertNoContent();
    }

    public function test_mine_lists_only_your_own_uploads(): void
    {
        $this->paper('student', ['title' => 'Mine']);
        $this->paper('admin', ['title' => 'Admin paper']);
        $this->paper('student2', ['title' => 'Someone else']);

        $this->assertSame(['Mine'], $this->titles('student', '/api/exam-papers?mine=true'));
        $this->assertSame(['Admin paper'], $this->titles('admin', '/api/exam-papers?mine=1'));
    }

    public function test_a_second_decision_on_the_same_upload_is_a_conflict(): void
    {
        $id = $this->paper('student')->json('id');

        $this->actAs('admin');
        $this->postJson("/api/exam-papers/$id/reject", ['note' => 'Wrong course'])->assertOk();
        // a second admin who still had the old page open
        $this->asUser(User::factory()->role('admin')->create());
        $this->postJson("/api/exam-papers/$id/reject", ['note' => 'Blurry'])->assertStatus(409)
            ->assertExactJson(['detail' => 'This exam paper is already rejected']);
        $this->assertSame('Wrong course', ExamPaper::find($id)->review_note);
        $this->assertSame(1, Notification::where('user_id', $this->people['student']->id)->count());   // told once
    }

    public function test_a_long_title_and_note_fit_in_the_notification(): void
    {
        $title = str_repeat('T', 200);   // the longest title allowed
        $note = str_repeat('n', UploadReview::NOTE_MAX);
        $id = $this->paper('student', ['title' => $title])->json('id');

        $this->actAs('admin');
        $this->postJson("/api/exam-papers/$id/reject", ['note' => $note])->assertOk();
        $message = Notification::where('user_id', $this->people['student']->id)->sole()->message;
        $this->assertStringContainsString($title, $message);
        $this->assertStringEndsWith("Reason: $note", $message);
    }

    public function test_a_reviewer_may_correct_the_instructor_name_on_approve(): void
    {
        $id = $this->material('student', ['instructor_name' => 'dr ahmed'])->json('id');

        $this->actAs('admin');
        $this->postJson("/api/lecture-materials/$id/approve", ['instructor_name' => str_repeat('x', 101)])->assertStatus(422);
        $this->postJson("/api/lecture-materials/$id/approve", ['instructor_name' => '  Dr. Ahmed Raza '])->assertOk()
            ->assertJsonPath('status', 'approved')->assertJsonPath('instructor_name', 'Dr. Ahmed Raza');

        $other = $this->material('student', ['instructor_name' => 'Dr. Teacher'])->json('id');
        $this->actAs('admin');
        $this->postJson("/api/lecture-materials/$other/approve")->assertOk()->assertJsonPath('instructor_name', 'Dr. Teacher');   // kept
    }

    public function test_a_missing_upload_is_a_404_before_a_bad_note_is_a_422(): void
    {
        $this->actAs('admin');
        $this->postJson('/api/exam-papers/999/reject', ['note' => str_repeat('x', 301)])->assertNotFound();
        $this->postJson('/api/lecture-materials/999/approve', ['instructor_name' => str_repeat('x', 101)])->assertNotFound();
    }

    public function test_reviewed_uploaders_may_send_safe_file_types_only(): void
    {
        $this->paper('student', ['file' => Files::upload('old.doc', Files::ole())])->assertStatus(400)
            ->assertExactJson(['detail' => "File type .doc not allowed. Allowed: ['.docx', '.jpeg', '.jpg', '.pdf', '.png']"]);
        $this->material('student', ['file' => Files::upload('slides.ppt', Files::ole())])->assertStatus(400);
        $this->material('student', ['file' => Files::upload('slides.pptx', Files::pptx())])->assertCreated();

        // admins keep the full list
        $this->paper('admin', ['file' => Files::upload('old.doc', Files::ole())])->assertCreated();
        $this->material('admin', ['file' => Files::upload('slides.ppt', Files::ole())])->assertCreated();
    }

    public function test_a_failed_reviewer_notification_does_not_fail_the_upload(): void
    {
        Log::spy();
        Schema::drop('notifications');   // telling the reviewers will throw

        $this->paper('student', ['title' => 'Still saved'])->assertCreated()->assertJsonPath('status', 'pending');
        $this->assertSame(1, ExamPaper::where('title', 'Still saved')->count());
        Log::shouldHaveReceived('error')->withArgs(fn ($msg) => $msg === 'Upload review: reviewers not notified')->once();
    }

    // ------------------------------------------------------------ added after review (#131)

    public function test_decide_itself_refuses_an_hod(): void
    {
        // The route middleware stops an HOD first, so this 403 can't be reached over
        // HTTP; it is the second wall, for any other caller of decide().
        $paper = ExamPaper::findOrFail($this->paper('student')->json('id'));

        foreach ([true, false] as $approve) {
            try {
                UploadReview::decide($paper, $this->people['hod'], $approve, null, 'exam paper');
                $this->fail('decide() let an HOD review');
            } catch (HttpException $e) {
                $this->assertSame([403, 'Only an admin can review this exam paper'], [$e->getStatusCode(), $e->getMessage()]);
            }
        }
        $this->assertSame('pending', $paper->fresh()->status);
    }

    public function test_the_migration_keeps_review_notifications_for_admins_only(): void
    {
        $hod = $this->people['hod'];
        $admin = $this->people['admin'];
        // A HOD who has been made a teacher since: their old notice would 404 as well.
        $exHod = User::factory()->role('teacher')->create();
        $retired = User::factory()->role('admin')->create(['is_active' => false]);
        Notification::create(['user_id' => $hod->id, 'type' => 'upload_pending', 'message' => 'old', 'related_id' => 1]);
        Notification::create(['user_id' => $hod->id, 'type' => 'swap_requested', 'message' => 'keep', 'related_id' => 2]);
        Notification::create(['user_id' => $exHod->id, 'type' => 'upload_pending', 'message' => 'old', 'related_id' => 1]);
        Notification::create(['user_id' => $admin->id, 'type' => 'upload_pending', 'message' => 'keep', 'related_id' => 1]);
        Notification::create(['user_id' => $retired->id, 'type' => 'upload_pending', 'message' => 'keep', 'related_id' => 1]);

        (require database_path('migrations/2026_12_01_000001_drop_hod_upload_review_notifications.php'))->up();

        $left = Notification::orderBy('id')->get()->map(fn ($n) => [$n->user_id, $n->type])->all();
        $this->assertSame([[$hod->id, 'swap_requested'], [$admin->id, 'upload_pending'], [$retired->id, 'upload_pending']], $left);
    }

    public function test_the_migration_drops_staffs_upload_notifications(): void
    {
        // #140: the Archive is students' and admins'; staff's old upload notices would 403
        foreach (['teacher', 'hod', 'coordinator', 'student', 'admin'] as $who) {
            foreach (['upload_approved', 'upload_rejected', 'swap_approved'] as $type) {
                Notification::create(['user_id' => $this->people[$who]->id, 'type' => $type, 'message' => $who, 'related_id' => 1]);
            }
        }

        (require database_path('migrations/2026_12_03_000003_drop_staff_upload_notifications.php'))->up();

        $left = Notification::orderBy('id')->get()->map(fn ($n) => $n->message.' '.$n->type)->all();
        $this->assertSame([
            'teacher swap_approved', 'hod swap_approved', 'coordinator swap_approved',
            'student upload_approved', 'student upload_rejected', 'student swap_approved',
            'admin upload_approved', 'admin upload_rejected', 'admin swap_approved',
        ], $left);
    }

    public function test_no_active_admin_is_logged_and_the_upload_still_saves(): void
    {
        Log::spy();
        $this->people['admin']->forceFill(['is_active' => false])->save();

        $this->paper('student', ['title' => 'Nobody told'])->assertCreated()->assertJsonPath('status', 'pending');
        $this->assertSame(0, Notification::where('type', 'upload_pending')->count());
        Log::shouldHaveReceived('warning')->withArgs(fn ($msg) => $msg === 'Upload review: no active admin to tell')->once();
    }

    public function test_only_an_admins_upload_skips_review(): void
    {
        // initialStatus() itself, for any caller: every non-admin role is reviewed
        foreach (['student', 'teacher', 'hod', 'coordinator'] as $who) {
            $this->assertSame('pending', UploadReview::initialStatus($this->people[$who]), $who);
        }
        $this->assertSame('approved', UploadReview::initialStatus($this->people['admin']));
    }
}

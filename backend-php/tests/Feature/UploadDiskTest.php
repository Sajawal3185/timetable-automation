<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\Support\Files;
use Tests\Support\SeedsArchive;
use Tests\TestCase;

/**
 * Uploads follow UPLOAD_DISK: on Render that is "s3" pointed at Supabase Storage,
 * because Render's own disk is wiped on every redeploy. Storage::fake('s3') stands
 * in for Supabase here; uploads:check is what proves the real keys on staging.
 */
class UploadDiskTest extends TestCase
{
    use SeedsArchive;

    private const JSON = ['Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedArchive();   // fakes 'local'
    }

    public function test_papers_and_materials_go_to_the_configured_disk(): void
    {
        config(['timetable.uploads.disk' => 's3']);
        Storage::fake('s3');
        $this->actAs('teacher');

        $paper = $this->post('/api/exam-papers', ['course_id' => $this->c1->id, 'title' => 'Midterm', 'term' => 'Fall 2025',
            'exam_type' => 'midterm', 'file' => Files::upload('paper.pdf', Files::pdf())], self::JSON)->assertCreated();
        $material = $this->post('/api/lecture-materials', ['course_id' => $this->c1->id, 'title' => 'Week 1',
            'material_type' => 'slides', 'file' => Files::upload('week1.pdf', Files::pdf())], self::JSON)->assertCreated();

        $this->assertCount(1, Storage::disk('s3')->allFiles('exam_papers'));
        $this->assertCount(1, Storage::disk('s3')->allFiles('lecture_materials'));
        $this->assertSame([], Storage::disk('local')->allFiles());   // nothing on Render's own disk

        $download = $this->get("/api/exam-papers/{$paper->json('id')}/download", self::JSON)->assertOk();
        $this->assertSame(Files::pdf(), $download->streamedContent());
        $this->get("/api/lecture-materials/{$material->json('id')}/download", self::JSON)->assertOk();

        $this->delete("/api/exam-papers/{$paper->json('id')}", [], self::JSON)->assertNoContent();
        $this->assertSame([], Storage::disk('s3')->allFiles('exam_papers'));   // the file goes with the row
    }

    public function test_uploads_check_passes_on_a_working_disk(): void
    {
        $root = sys_get_temp_dir().'/uploads-check-'.bin2hex(random_bytes(4));
        config(['filesystems.disks.local.root' => $root, 'timetable.uploads.disk' => 'local']);

        $this->artisan('uploads:check')
            ->expectsOutputToContain('local is wiped on every Render redeploy')
            ->expectsOutputToContain('Uploads work on this disk.')
            ->assertExitCode(0);
        $this->assertSame([], glob("$root/healthcheck/*") ?: []);   // the test file is deleted again
    }

    public function test_uploads_check_reports_a_broken_disk(): void
    {
        // A local disk whose root is a FILE cannot hold folders: every write fails.
        $root = tempnam(sys_get_temp_dir(), 'not-a-dir');
        config(['filesystems.disks.broken' => ['driver' => 'local', 'root' => $root], 'timetable.uploads.disk' => 'broken']);

        $this->artisan('uploads:check')->expectsOutputToContain('FAILED')->assertExitCode(1);
    }
}

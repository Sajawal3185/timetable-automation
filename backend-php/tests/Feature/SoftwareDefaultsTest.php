<?php

namespace Tests\Feature;

use App\Models\SoftwareResource;
use App\Services\SoftwareDefaults;
use Tests\TestCase;

/** The Archive's starting software list (database/data/software-defaults.json, from the old fixed page list). */
class SoftwareDefaultsTest extends TestCase
{
    public function test_the_file_is_valid_for_the_api(): void
    {
        $rows = json_decode((string) file_get_contents(database_path(SoftwareDefaults::FILE)), true);

        $this->assertCount(60, $rows);
        $this->assertCount(60, array_unique(array_map(fn ($r) => mb_strtolower($r['name']), $rows)));
        foreach ($rows as $r) {
            // the same limits the API checks (SoftwareResourceController::rules)
            $this->assertTrue(mb_strlen($r['name']) <= 120 && mb_strlen($r['category']) <= 50 && mb_strlen($r['courses']) <= 500
                && mb_strlen($r['platforms']) <= 100 && mb_strlen($r['download_url']) <= 500, $r['name']);
            $this->assertMatchesRegularExpression('#^https?://[^/\s]+#', $r['download_url'], $r['name']);
            $this->assertNotSame('', $r['instructions'], $r['name']);
        }
    }

    public function test_it_adds_missing_tools_once_and_leaves_edits_alone(): void
    {
        SoftwareResource::create(['name' => 'eclipse ide', 'download_url' => 'https://example.org/my-mirror', 'category' => 'Mine']);

        $this->artisan('software:defaults')->expectsOutputToContain('59 tools added, 1 were already there')->assertExitCode(0);
        $this->assertSame(60, SoftwareResource::count());
        $this->assertSame('https://example.org/my-mirror', SoftwareResource::where('name', 'eclipse ide')->value('download_url'));   // kept
        $idea = SoftwareResource::where('name', 'IntelliJ IDEA Community')->sole();
        $this->assertSame(['IDE', 'Windows, macOS, Linux'], [$idea->category, $idea->platforms]);
        $this->assertStringContainsString('Object Oriented Programming', $idea->courses);

        SoftwareResource::where('name', 'NetBeans')->delete();   // an admin removed one: only a re-run brings it back
        $this->assertSame(['added' => 1, 'existing' => 59], SoftwareDefaults::import());
        $this->assertSame(['added' => 0, 'existing' => 60], SoftwareDefaults::import());
    }
}

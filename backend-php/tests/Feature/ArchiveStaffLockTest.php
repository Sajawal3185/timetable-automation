<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Support\Roles;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * Since 3 Dec the Archive is for students and admins only (review of #140):
 * EVERY Archive endpoint refuses teachers, HODs and coordinators with a 403,
 * before anything else happens. The routes are read from the router, so a new
 * Archive endpoint is covered without touching this test.
 */
class ArchiveStaffLockTest extends TestCase
{
    /** URL prefixes of the Archive's endpoints. */
    private const ARCHIVE = ['api/exam-papers', 'api/lecture-materials', 'api/software-resources', 'api/gpa'];

    /** @return list<array{string, string}> [method, uri] with ids filled in */
    private function archiveRoutes(): array
    {
        $found = [];
        foreach (Router::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $uri = $route->uri();
            if (! collect(self::ARCHIVE)->contains(fn ($p) => $uri === $p || str_starts_with($uri, "$p/"))) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $found[] = [$method, '/'.preg_replace('/\{[^}]+\}/', '1', $uri)];
            }
        }

        return $found;
    }

    public function test_every_archive_endpoint_refuses_staff(): void
    {
        $routes = $this->archiveRoutes();
        // the four groups, each with reads and writes (a sanity check on the prefixes)
        $this->assertGreaterThanOrEqual(20, count($routes));

        $dept = Department::factory()->create(['code' => 'SE']);
        foreach (Roles::DEPARTMENT_STAFF as $role) {   // teacher, hod, coordinator
            $this->asRole($role, ['department_id' => $dept->id]);
            foreach ($routes as [$method, $uri]) {
                $this->json($method, $uri)->assertStatus(403)->assertJson(['detail' => Roles::DENIED],
                    "$role, $method $uri");
            }
        }
    }

    public function test_students_and_admins_get_past_the_role_check(): void
    {
        foreach ([Roles::STUDENT, Roles::ADMIN] as $role) {
            $this->asRole($role);
            foreach ([['GET', '/api/exam-papers'], ['GET', '/api/lecture-materials'], ['GET', '/api/software-resources'],
                ['GET', '/api/gpa/records']] as [$method, $uri]) {
                $this->json($method, $uri)->assertOk();
            }
        }
    }
}

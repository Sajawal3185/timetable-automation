<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SoftwareItemResource;
use App\Models\Course;
use App\Models\SoftwareResource;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Course software directory (routers/software.py). */
class SoftwareResourceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $p = $request->validate([
            'course_id' => ['nullable', 'integer'],
            'category' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
            'skip' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:300'],
        ]);

        $query = SoftwareResource::query()->orderBy('name')->orderBy('id');

        if (! empty($p['course_id'])) {
            $query->where('course_id', (int) $p['course_id']);
        }
        if (! empty($p['category'])) {
            $query->where('category', 'like', $p['category']);   // case-insensitive, like ilike
        }
        if (! empty($p['q'])) {
            $like = '%'.$p['q'].'%';
            $query->where(function ($w) use ($like) {
                $w->where('name', 'like', $like)->orWhere('description', 'like', $like);
            });
        }

        $items = $query->offset((int) ($p['skip'] ?? 0))->limit((int) ($p['limit'] ?? 100))->get();

        return response()->json($items->map(fn ($i) => $this->out($i))->all());
    }

    public function show(int $itemId): JsonResponse
    {
        return response()->json($this->out($this->findOrFail($itemId)));
    }

    public function store(Request $request): JsonResponse
    {
        self::refuseUnlinkedTeacher($request);
        $data = $request->validate($this->rules(false));
        $this->checkCourse($data['course_id'] ?? null);

        $item = SoftwareResource::create($data);

        return response()->json($this->out($item->refresh()), 201);
    }

    public function update(Request $request, int $itemId): JsonResponse
    {
        self::refuseUnlinkedTeacher($request);
        $data = $request->validate($this->rules(true));   // 422 before 404, like FastAPI
        $item = $this->findOrFail($itemId);
        $this->checkCourse($data['course_id'] ?? null);

        $item->update($data);

        return response()->json($this->out($item->refresh()));
    }

    public function destroy(Request $request, int $itemId): Response
    {
        self::refuseUnlinkedTeacher($request);
        $this->findOrFail($itemId)->delete();

        return response()->noContent();
    }

    /**
     * A teacher who signed up themselves (#138) and isn't linked to a teacher record
     * yet changes nothing here: nobody has vouched for them (as D2 holds their
     * uploads for review). Linked teachers, HODs and admins may.
     */
    private static function refuseUnlinkedTeacher(Request $request): void
    {
        $user = $request->user();
        if (Roles::of($user) === Roles::TEACHER && ! $user->teacher()->exists()) {
            abort(403, 'Your account is not linked to a teacher record yet. Ask your coordinator or an admin to link it.');
        }
    }

    private function findOrFail(int $id): SoftwareResource
    {
        return SoftwareResource::find($id) ?? abort(404, 'Software resource not found');
    }

    private function checkCourse(mixed $courseId): void
    {
        if ($courseId !== null && ! Course::whereKey($courseId)->exists()) {
            abort(404, 'Course not found');
        }
    }

    /** Same limits as SoftwareIn / SoftwareUpdate. For update every field is optional, but required ones cannot be null. */
    private function rules(bool $partial): array
    {
        $req = $partial ? ['sometimes', 'required'] : ['required'];

        $httpUrl = function (string $attr, mixed $value, \Closure $fail) {
            $parts = is_string($value) ? parse_url($value) : false;
            $scheme = strtolower($parts['scheme'] ?? '');
            if (! $parts || ! in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
                $fail("$attr must be an http or https URL");
            }
        };

        // Lengths are the columns' (software_resources migration), as in SoftwareIn;
        // a longer value would be a 500 from MySQL instead of a 422.
        return [
            'name' => [...$req, 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:50'],   // optional in Python, and can be cleared
            'download_url' => [...$req, 'string', 'min:8', 'max:500', $httpUrl],
            'description' => ['nullable', 'string'],
            'instructions' => ['nullable', 'string'],
            'course_id' => ['nullable', 'integer'],
        ];
    }

    private function out(SoftwareResource $item): array
    {
        return (new SoftwareItemResource($item))->resolve();
    }
}

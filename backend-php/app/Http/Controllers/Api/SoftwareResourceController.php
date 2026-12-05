<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SoftwareItemResource;
use App\Models\Course;
use App\Models\SoftwareResource;
use App\Support\Text;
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
        // % and _ are plain characters in both (review of #144), as on the users screen
        if (! empty($p['category'])) {   // the whole category, any case (Python's ilike)
            $query->whereRaw("LOWER(category) LIKE ? ESCAPE '!'", [Text::likeExact(mb_strtolower($p['category']))]);
        }
        $q = Text::strip($p['q'] ?? '');
        if ($q !== '') {
            $like = Text::likeContains(mb_strtolower($q));
            $query->where(fn ($w) => $w->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(courses) LIKE ? ESCAPE '!'", [$like]));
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
        $data = self::tidyLists($request->validate($this->rules(false)));
        $this->checkCourse($data['course_id'] ?? null);

        $item = SoftwareResource::create($data);

        return response()->json($this->out($item->refresh()), 201);
    }

    public function update(Request $request, int $itemId): JsonResponse
    {
        $data = self::tidyLists($request->validate($this->rules(true)));   // 422 before 404, like FastAPI
        $item = $this->findOrFail($itemId);
        $this->checkCourse($data['course_id'] ?? null);

        $item->update($data);

        return response()->json($this->out($item->refresh()));
    }

    public function destroy(int $itemId): Response
    {
        $this->findOrFail($itemId)->delete();

        return response()->noContent();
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
            'instructions' => ['nullable', 'string'],   // one step per line on the Archive page
            'course_id' => ['nullable', 'integer'],
            'courses' => ['nullable', 'string', 'max:500'],    // course names, comma-separated
            'platforms' => ['nullable', 'string', 'max:100'],  // "Windows, macOS, Linux"
        ];
    }

    /**
     * courses and platforms are comma-separated lists: saved as "A, B" whatever
     * the spacing sent ("A,B", " A , B ,"), so filters and the page see one form.
     * Nothing left (only commas or spaces) is null. Public for SoftwareDefaults.
     */
    public static function tidyLists(array $data): array
    {
        foreach (['courses', 'platforms'] as $field) {
            if (array_key_exists($field, $data) && is_string($data[$field])) {
                $parts = array_values(array_filter(array_map(fn ($s) => trim(preg_replace('/\s+/u', ' ', $s)), explode(',', $data[$field])), fn ($s) => $s !== ''));
                $data[$field] = $parts === [] ? null : implode(', ', $parts);
            }
        }

        return $data;
    }

    private function out(SoftwareResource $item): array
    {
        return (new SoftwareItemResource($item))->resolve();
    }
}

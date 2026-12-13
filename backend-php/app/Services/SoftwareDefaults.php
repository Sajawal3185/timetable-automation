<?php

namespace App\Services;

use App\Http\Controllers\Api\SoftwareResourceController;
use App\Models\SoftwareResource;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The software list the Archive started with (the 60 tools that were fixed in
 * frontend/js/resources.js until 3 Dec), in database/data/software-defaults.json.
 * Since then admins keep the list through the API; this only fills it once.
 *
 * Adds each tool whose name (ignoring case) is not in the table yet and never
 * changes a tool that is there, so an admin's edits stay. Run it once after the
 * first deploy (`php artisan software:defaults`); the demo seed runs it too.
 * Running it again later brings back any of these tools an admin deleted, and
 * so does `demo:seed` (it runs this): never run either on production after an
 * admin has started removing tools (DEPLOY.md). Two admins running it at the
 * same moment could add a tool twice (there is no unique index on the name);
 * it is a one-off command, so that is left as it is.
 */
final class SoftwareDefaults
{
    public const FILE = 'data/software-defaults.json';   // under database/

    /** Every tool in the file has these keys (a value may be null, the name may not). */
    private const FIELDS = ['name', 'category', 'description', 'download_url', 'instructions', 'courses', 'platforms'];

    /** @return array{added: int, existing: int} */
    public static function import(?string $path = null): array   // another file: tests only
    {
        $path ??= database_path(self::FILE);
        $rows = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($rows)) {
            throw new RuntimeException('Cannot read '.$path);
        }

        // Every row is checked before anything is written (review of #144): a broken
        // file stops with the row's number and saves nothing.
        foreach ($rows as $i => $row) {
            $missing = is_array($row) ? array_diff(self::FIELDS, array_keys($row)) : self::FIELDS;
            if ($missing !== [] || ! is_string($row['name'] ?? null) || trim($row['name']) === '') {
                throw new RuntimeException(self::FILE.', tool '.($i + 1).': needs '.implode(', ', $missing ?: ['a name']));
            }
        }

        return DB::transaction(function () use ($rows) {
            $known = SoftwareResource::query()->pluck('name')->map(fn ($n) => mb_strtolower(trim((string) $n)))->flip();
            $added = $existing = 0;
            foreach ($rows as $row) {
                $key = mb_strtolower(trim($row['name']));
                if ($known->has($key)) {   // in the table, or earlier in this file
                    $existing++;

                    continue;
                }
                SoftwareResource::create(SoftwareResourceController::tidyLists(array_intersect_key($row, array_flip(self::FIELDS))));
                $known->put($key, true);
                $added++;
            }

            return ['added' => $added, 'existing' => $existing];
        });
    }
}

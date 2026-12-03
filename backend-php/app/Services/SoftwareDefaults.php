<?php

namespace App\Services;

use App\Models\SoftwareResource;
use RuntimeException;

/**
 * The software list the Archive started with (the 60 tools that were fixed in
 * frontend/js/resources.js until 3 Dec), in database/data/software-defaults.json.
 * Since then admins keep the list through the API; this only fills it once.
 *
 * Adds each tool whose name (ignoring case) is not in the table yet and never
 * changes a tool that is there, so an admin's edits stay. Run it once after the
 * first deploy (`php artisan software:defaults`); the demo seed runs it too.
 * Running it again later brings back any of these tools an admin deleted.
 */
final class SoftwareDefaults
{
    public const FILE = 'data/software-defaults.json';   // under database/

    /** @return array{added: int, existing: int} */
    public static function import(): array
    {
        $path = database_path(self::FILE);
        $rows = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($rows)) {
            throw new RuntimeException('Cannot read '.$path);
        }

        $known = SoftwareResource::query()->pluck('name')->map(fn ($n) => mb_strtolower(trim((string) $n)))->flip();
        $added = 0;
        foreach ($rows as $row) {
            $key = mb_strtolower(trim($row['name']));
            if ($known->has($key)) {
                continue;
            }
            SoftwareResource::create([
                'name' => $row['name'], 'category' => $row['category'], 'description' => $row['description'],
                'download_url' => $row['download_url'], 'instructions' => $row['instructions'],
                'courses' => $row['courses'], 'platforms' => $row['platforms'],
            ]);
            $known->put($key, true);
            $added++;
        }

        return ['added' => $added, 'existing' => count($rows) - $added];
    }
}

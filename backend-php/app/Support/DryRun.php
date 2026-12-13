<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The dry_run field of the import forms (timetable and department lists).
 *
 * Missing or blank means TRUE: only a report, nothing saved (review of #137).
 * filter_var() reads '' and null as false, so a form that sent `dry_run=` would
 * otherwise have saved. Saving needs an explicit false / 0 / no / off.
 */
final class DryRun
{
    public static function from(Request $request): bool
    {
        $raw = $request->input('dry_run');
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return true;
        }
        $value = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($value === null) {
            throw ValidationException::withMessages(['dry_run' => 'Input should be a valid boolean']);
        }

        return $value;
    }
}

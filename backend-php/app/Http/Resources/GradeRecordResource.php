<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** GradeRecordOut in backend/app/schemas/portal.py (same fields, same order). */
class GradeRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'term' => $this->term,
            'course_code' => $this->course_code,
            'course_title' => $this->course_title,
            'credit_hours' => (float) $this->credit_hours,   // decimal columns come back as strings
            'grade' => $this->grade,
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * rooms table (backend/app/models/room.py). department_id: the department the
 * room belongs to, or null for a shared room.
 */
class Room extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['name', 'canonical_code', 'capacity', 'room_type', 'building', 'department_id'];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'department_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Room::usableBy($departmentId): that department's rooms plus the shared ones.
     * No department (an old section without one): the shared rooms only, as
     * isUsableBy() says (review of #137; it threw a TypeError before).
     */
    public function scopeUsableBy(Builder $query, int|string|null $departmentId): void
    {
        $query->where(fn (Builder $w) => $w->whereNull('department_id')
            ->when($departmentId !== null, fn (Builder $d) => $d->orWhere('department_id', $departmentId)));
    }

    /** May a class of this department use this room? */
    public function isUsableBy(int|string|null $departmentId): bool
    {
        return $this->department_id === null
            || ($departmentId !== null && (int) $this->department_id === (int) $departmentId);
    }
}

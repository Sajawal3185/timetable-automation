<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An archive upload (exam paper, lecture material) that may wait for review:
 * status is pending, approved or rejected. Only approved rows are public.
 * The rules (who uploads as pending, who reviews) are in App\Services\UploadReview.
 */
trait Reviewable
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED];

    public function initializeReviewable(): void
    {
        $this->mergeFillable(['status', 'reviewed_by', 'reviewed_at', 'review_note']);
        $this->mergeCasts(['reviewed_by' => 'integer', 'reviewed_at' => 'datetime']);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where($this->qualifyColumn('status'), self::APPROVED);
    }
}

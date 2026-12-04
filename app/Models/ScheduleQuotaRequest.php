<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['assessment_id', 'school_id', 'requested_by', 'requested_count', 'reason', 'evidence_path', 'status', 'approved_count', 'reviewed_by', 'review_note', 'reviewed_at'])]
class ScheduleQuotaRequest extends Model
{
    protected function casts(): array
    {
        return ['requested_count' => 'integer', 'approved_count' => 'integer', 'reviewed_at' => 'datetime'];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}

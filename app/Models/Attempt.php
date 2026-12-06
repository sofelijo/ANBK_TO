<?php

namespace App\Models;

use App\Enums\AttemptStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'public_id', 'assessment_id', 'assessment_schedule_id', 'user_id', 'status', 'started_at', 'deadline_at',
    'archive_slot', 'archived_at', 'submitted_at', 'grading_queued_at', 'grading_failed_at', 'result_available_at', 'duration_seconds', 'score', 'max_score', 'summary',
])]
class Attempt extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::addGlobalScope('current', fn ($query) => $query->where('attempts.archive_slot', 0));
    }

    protected function casts(): array
    {
        return [
            'status' => AttemptStatus::class,
            'archived_at' => 'datetime',
            'started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'submitted_at' => 'datetime',
            'grading_queued_at' => 'datetime',
            'grading_failed_at' => 'datetime',
            'result_available_at' => 'datetime',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
        ];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(AssessmentSchedule::class, 'assessment_schedule_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function answers(): HasMany
    {
        return $this->hasMany(AttemptAnswer::class);
    }

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class, 'attempt_question')
            ->withPivot(['position', 'points', 'snapshot'])
            ->orderByPivot('position');
    }

    public function competencyResults(): HasMany
    {
        return $this->hasMany(CompetencyResult::class);
    }

    public function recommendations(): HasMany
    {
        return $this->hasMany(Recommendation::class)->orderBy('position');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AttemptEvent::class);
    }

    public function expiresAt(): CarbonInterface
    {
        return $this->deadline_at ?? $this->started_at->copy()->addMinutes($this->assessment->duration_minutes);
    }

    public function isExpired(): bool
    {
        return $this->expiresAt()->lte(now());
    }
}

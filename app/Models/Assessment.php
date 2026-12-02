<?php

namespace App\Models;

use App\Enums\AssessmentStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'subject_id', 'created_by', 'title', 'description', 'grade_level',
    'duration_minutes', 'status', 'starts_at', 'ends_at', 'settings', 'competency_slots',
])]
class Assessment extends Model
{
    use HasFactory;

    public const TYPE_REGULAR = 'regular';

    public const TYPE_TOGETHER = 'together';

    protected function casts(): array
    {
        return [
            'status' => AssessmentStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'settings' => 'array',
            'competency_slots' => 'array',
        ];
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function questions(): BelongsToMany
    {
        return $this->belongsToMany(Question::class)
            ->withPivot(['position', 'points', 'snapshot'])
            ->orderByPivot('position');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(AssessmentSchedule::class);
    }

    public function assessmentType(): string
    {
        return data_get($this->settings, 'type') === self::TYPE_TOGETHER
            ? self::TYPE_TOGETHER
            : self::TYPE_REGULAR;
    }

    public function requiresSchoolSchedule(): bool
    {
        return $this->assessmentType() === self::TYPE_TOGETHER;
    }

    public function reviewReleaseAt(): ?CarbonInterface
    {
        if (! $this->requiresSchoolSchedule()) {
            return null;
        }
        $custom = data_get($this->settings, 'review_release_at');
        $release = $custom ? CarbonImmutable::parse($custom) : $this->ends_at;

        if (! $release) {
            return null;
        }
        // Participants retain their full duration, even beyond the booked window.
        $latestStart = $this->attempts()->max('started_at');
        $latestDeadline = $latestStart
            ? CarbonImmutable::parse($latestStart)->addMinutes($this->duration_minutes)
            : null;
        // Extending a package or retaining a later booking must not expose its keys.
        foreach ([$this->ends_at, $this->schedules()->max('ends_at'), $latestDeadline] as $end) {
            if (! $end) {
                continue;
            }
            $end = CarbonImmutable::parse($end);
            if ($release->lt($end)) {
                $release = $end;
            }
        }

        return $release;
    }

    public function reviewIsReleased(): bool
    {
        if (! $this->requiresSchoolSchedule()) {
            return true;
        }

        return ($release = $this->reviewReleaseAt()) !== null && $release->lte(now());
    }

    public function scheduleUnavailableReason(CarbonInterface $startsAt, CarbonInterface $endsAt): ?string
    {
        if ($this->requiresSchoolSchedule() && ($release = data_get($this->settings, 'review_release_at'))
            && $endsAt->gt(CarbonImmutable::parse($release))) {
            return 'Sesi harus selesai sebelum jadwal rilis pembahasan. Perbarui jadwal rilis pembahasan jika periode paket diperpanjang.';
        }
        if (($this->starts_at && $startsAt->lt($this->starts_at))
            || ($this->ends_at && $endsAt->gt($this->ends_at))) {
            return 'Sesi harus berada dalam periode tanggal dan jam pengerjaan paket.';
        }

        $dates = data_get($this->settings, 'allowed_schedule_dates', []);
        if ($dates !== [] && ! in_array($startsAt->format('Y-m-d'), $dates, true)) {
            return 'Tanggal ini tidak diizinkan untuk pengambilan sesi paket yang dipilih.';
        }

        return null;
    }
}

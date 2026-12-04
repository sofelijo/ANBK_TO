<?php

namespace App\Models;

use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Support\StorageUrl;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'author_id', 'parent_id', 'revision_of_id', 'version', 'superseded_by_id',
    'story_generation_id', 'competency_id', 'question_blueprint_id', 'type', 'status',
    'title', 'stimulus', 'prompt', 'explanation', 'difficulty', 'grade_level',
    'cognitive_level', 'metadata', 'approved_by', 'approved_at',
])]
class Question extends Model
{
    use HasFactory;

    public const REQUIRED_VERIFICATIONS = 3;

    protected $appends = ['illustration_url', 'secondary_illustration_url', 'additional_illustration_urls', 'explanation_image_url', 'matrix_row_image_urls', 'option_image_urls'];

    protected function casts(): array
    {
        return [
            'type' => QuestionType::class,
            'status' => QuestionStatus::class,
            'metadata' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    protected function illustrationUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            $disk = data_get($this->metadata, 'illustration.disk');
            $path = data_get($this->metadata, 'illustration.path');

            if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
                return null;
            }

            return StorageUrl::for($disk, $path);
        });
    }

    protected function explanationImageUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            $disk = data_get($this->metadata, 'explanation_illustration.disk');
            $path = data_get($this->metadata, 'explanation_illustration.path');

            if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
                return null;
            }

            return StorageUrl::for($disk, $path);
        });
    }

    protected function secondaryIllustrationUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            $disk = data_get($this->metadata, 'secondary_illustration.disk');
            $path = data_get($this->metadata, 'secondary_illustration.path');

            if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
                return null;
            }

            return StorageUrl::for($disk, $path);
        });
    }

    protected function additionalIllustrationUrls(): Attribute
    {
        return Attribute::get(fn (): array => collect(data_get($this->metadata, 'additional_illustrations', []))
            ->map(function (array $illustration): ?string {
                $disk = $illustration['disk'] ?? null;
                $path = $illustration['path'] ?? null;

                return is_string($disk) && $disk !== '' && is_string($path) && $path !== ''
                    ? StorageUrl::for($disk, $path)
                    : null;
            })
            ->filter()
            ->values()
            ->all());
    }

    protected function matrixRowImageUrls(): Attribute
    {
        return Attribute::get(fn (): array => collect(data_get($this->metadata, 'matrix_rows', []))
            ->mapWithKeys(function (array $row): array {
                $rowId = $row['id'] ?? null;
                $disk = data_get($row, 'illustration.disk');
                $path = data_get($row, 'illustration.path');

                if (! is_string($rowId) || $rowId === '' || ! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
                    return [];
                }

                return [$rowId => StorageUrl::for($disk, $path)];
            })
            ->all());
    }

    protected function optionImageUrls(): Attribute
    {
        return Attribute::get(fn (): array => collect(data_get($this->metadata, 'option_illustrations', []))
            ->map(function (mixed $illustration): ?string {
                if (! is_array($illustration)) {
                    return null;
                }

                $disk = $illustration['disk'] ?? null;
                $path = $illustration['path'] ?? null;

                return is_string($disk) && $disk !== '' && is_string($path) && $path !== ''
                    ? StorageUrl::for($disk, $path)
                    : null;
            })
            ->all());
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id')->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function revisionOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revision_of_id');
    }

    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(self::class, 'revision_of_id');
    }

    public function storyGeneration(): BelongsTo
    {
        return $this->belongsTo(AiGeneration::class, 'story_generation_id');
    }

    public function bundleQuestions(): HasMany
    {
        return $this->hasMany(self::class, 'story_generation_id', 'story_generation_id')
            ->whereNull('superseded_by_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function competency(): BelongsTo
    {
        return $this->belongsTo(Competency::class);
    }

    public function questionBlueprint(): BelongsTo
    {
        return $this->belongsTo(QuestionBlueprint::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('position');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(QuestionReview::class)->latest('reviewed_at');
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(QuestionVerification::class)->latest('verified_at');
    }

    public function reviewComments(): HasMany
    {
        return $this->hasMany(QuestionReviewComment::class)->latest();
    }

    public function assessments(): BelongsToMany
    {
        return $this->belongsToMany(Assessment::class)
            ->withPivot(['position', 'points', 'snapshot']);
    }
}

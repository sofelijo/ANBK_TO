<?php

namespace App\Services;

use App\Enums\QuestionStatus;
use App\Models\Assessment;
use App\Models\Question;
use App\Support\StorageUrl;

class QuestionSnapshotService
{
    /** Refresh a draft package without touching the separate snapshots owned by attempts. */
    public function useLatestPublishedRevisions(Assessment $assessment): int
    {
        $questions = $assessment->questions()->lockForUpdate()->get();
        $replacements = [];
        foreach ($questions as $question) {
            $latest = $question;
            $visited = [$question->id];
            while ($latest->superseded_by_id !== null) {
                $next = Question::query()->lockForUpdate()->find($latest->superseded_by_id);
                if (! $next || in_array($next->id, $visited, true)) {
                    break;
                }
                $visited[] = $next->id;
                $latest = $next;
            }
            if ($latest->id !== $question->id && $latest->status === QuestionStatus::Published) {
                $replacements[$question->id] = $latest;
            }
        }

        $targetIds = $questions->map(fn (Question $question) => ($replacements[$question->id] ?? $question)->id);
        abort_if($targetIds->unique()->count() !== $questions->count(), 422, 'Dua soal dalam paket mengarah ke revisi yang sama. Hapus salah satunya sebelum menerbitkan.');

        foreach ($questions as $question) {
            $latest = $replacements[$question->id] ?? null;
            if (! $latest) {
                continue;
            }
            $assessment->questions()->detach($question->id);
            $assessment->questions()->attach($latest->id, [
                'position' => $question->pivot->position,
                'points' => $question->pivot->points,
                'snapshot' => json_encode($this->build($latest), JSON_THROW_ON_ERROR),
            ]);
        }

        $settings = $assessment->settings ?? [];
        if ($replacements !== [] && isset($settings['candidate_question_ids'])) {
            $settings['candidate_question_ids'] = collect($settings['candidate_question_ids'])
                ->map(fn ($id) => isset($replacements[$id]) ? $replacements[$id]->id : (int) $id)
                ->unique()->values()->all();
            $assessment->update(['settings' => $settings]);
        }
        $assessment->unsetRelation('questions');

        return count($replacements);
    }

    public function build(Question $question): array
    {
        $question->loadMissing('options');

        return [
            'schema_version' => 1,
            'question_id' => $question->id,
            'question_version' => $question->version,
            'story_generation_id' => $question->story_generation_id,
            'generation_format' => data_get($question->metadata, 'generation_format'),
            'competency_id' => $question->competency_id,
            'question_blueprint_id' => $question->question_blueprint_id,
            'type' => $question->type->value,
            'title' => $question->title,
            'stimulus' => $question->stimulus,
            'prompt' => $question->prompt,
            'explanation' => $question->explanation,
            'difficulty' => $question->difficulty,
            'grade_level' => $question->grade_level,
            'cognitive_level' => $question->cognitive_level,
            'metadata' => $question->metadata,
            'options' => $question->options->map(fn ($option): array => [
                'id' => $option->id,
                'label' => $option->label,
                'content' => $option->content,
                'is_correct' => $option->is_correct,
                'position' => $option->position,
            ])->values()->all(),
        ];
    }

    public function forQuestion(Question $question): array
    {
        $snapshot = $this->decode($question->pivot?->snapshot);

        return $snapshot !== null
            ? $snapshot
            : $this->build($question);
    }

    public function hasSnapshot(Question $question): bool
    {
        return $this->decode($question->pivot?->snapshot) !== null;
    }

    public function snapshotAssessment(Assessment $assessment, bool $force = false): void
    {
        $assessment->loadMissing('questions.options');

        foreach ($assessment->questions as $question) {
            if (! $force && $this->decode($question->pivot->snapshot) !== null) {
                continue;
            }

            $assessment->questions()->updateExistingPivot($question->id, [
                'snapshot' => $this->build($question),
            ]);
        }

        $assessment->unsetRelation('questions');
    }

    public function illustrationUrl(array $snapshot): ?string
    {
        $disk = data_get($snapshot, 'metadata.illustration.disk');
        $path = data_get($snapshot, 'metadata.illustration.path');

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            return null;
        }

        return StorageUrl::for($disk, $path);
    }

    public function explanationImageUrl(array $snapshot): ?string
    {
        $disk = data_get($snapshot, 'metadata.explanation_illustration.disk');
        $path = data_get($snapshot, 'metadata.explanation_illustration.path');

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            return null;
        }

        return StorageUrl::for($disk, $path);
    }

    public function secondaryIllustrationUrl(array $snapshot): ?string
    {
        $disk = data_get($snapshot, 'metadata.secondary_illustration.disk');
        $path = data_get($snapshot, 'metadata.secondary_illustration.path');

        if (! is_string($disk) || $disk === '' || ! is_string($path) || $path === '') {
            return null;
        }

        return StorageUrl::for($disk, $path);
    }

    public function additionalIllustrationUrls(array $snapshot): array
    {
        return collect(data_get($snapshot, 'metadata.additional_illustrations', []))
            ->map(function (array $illustration): ?string {
                $disk = $illustration['disk'] ?? null;
                $path = $illustration['path'] ?? null;

                return is_string($disk) && $disk !== '' && is_string($path) && $path !== ''
                    ? StorageUrl::for($disk, $path)
                    : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    private function decode(mixed $snapshot): ?array
    {
        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true);
        }

        return is_array($snapshot) && $snapshot !== [] ? $snapshot : null;
    }
}

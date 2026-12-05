<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Database\Eloquent\Collection;

class QuestionOrderService
{
    public function __construct(private readonly QuestionSnapshotService $snapshots) {}

    public function shuffle(Collection $questions, string $seed): Collection
    {
        $questions->loadMissing('storyGeneration:id,request_payload');
        $groups = $questions->groupBy(fn (Question $question): string => $this->groupKey($question));

        // Keep each group's incoming package order; only shuffle the groups.
        $ordered = $groups->sortBy(fn ($group, string $key): string => hash('sha256', "{$seed}:{$key}"));

        return new Collection($ordered->flatten(1)->all());
    }

    public function groupKey(Question $question): string
    {
        $snapshot = $this->snapshots->forQuestion($question);
        $generationId = $snapshot['story_generation_id']
            ?? data_get($snapshot, 'metadata.story_generation_id', $question->story_generation_id);
        $format = $snapshot['generation_format']
            ?? data_get($snapshot, 'metadata.generation_format')
            ?? data_get($question->storyGeneration?->request_payload, 'format');

        return $generationId !== null && $format !== 'direct'
            ? "bundle:{$generationId}" : "question:{$question->id}";
    }
}

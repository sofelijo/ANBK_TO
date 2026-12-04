<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Assessment;
use Illuminate\Support\Facades\DB;

class SubAdminContentAccess
{
    public function restricted(): bool
    {
        return request()->user()?->hasRole(UserRole::SubAdmin) ?? false;
    }

    public function lockedAssessmentIds(): array
    {
        return $this->remember('assessments', fn () => Assessment::query()
            ->where('settings->type', Assessment::TYPE_TOGETHER)->get()
            ->reject(fn (Assessment $assessment) => $assessment->reviewIsReleased())
            ->modelKeys());
    }

    public function lockedQuestionIds(): array
    {
        return $this->remember('questions', function (): array {
            $assessmentIds = $this->lockedAssessmentIds();
            $ids = DB::table('assessment_question')->whereIn('assessment_id', $assessmentIds)->pluck('question_id')
                ->merge(DB::table('attempt_question')->whereIn('attempt_id', DB::table('attempts')
                    ->whereIn('assessment_id', $assessmentIds)->select('id'))->pluck('question_id'));
            foreach (Assessment::query()->whereKey($assessmentIds)->get() as $assessment) {
                $ids = $ids->merge(data_get($assessment->settings, 'candidate_question_ids', []));
            }
            // A bundle or another revision can expose the same stimulus and keys.
            do {
                $previous = $ids->unique()->values();
                $related = DB::table('questions')->whereIn('id', $previous)->get();
                $bundles = $related->pluck('story_generation_id')->filter()->unique();
                $ids = $previous->merge($related->pluck('parent_id')->filter())
                    ->merge($related->pluck('revision_of_id')->filter())
                    ->merge($related->pluck('superseded_by_id')->filter())
                    ->merge(DB::table('questions')->whereIn('story_generation_id', $bundles)
                        ->orWhereIn('parent_id', $previous)->orWhereIn('revision_of_id', $previous)
                        ->orWhereIn('superseded_by_id', $previous)->pluck('id'))->unique()->values();
            } while ($ids->count() !== $previous->count());

            return $ids->all();
        });
    }

    public function lockedGenerationIds(): array
    {
        return $this->remember('generations', fn () => DB::table('ai_generations')
            ->whereIn('id', DB::table('questions')->whereIn('id', $this->lockedQuestionIds())->select('story_generation_id'))
            ->orWhereIn('source_question_id', $this->lockedQuestionIds())
            ->orWhereIn('assessment_id', $this->lockedAssessmentIds())
            ->orWhereIn('attempt_id', DB::table('attempts')->whereIn('assessment_id', $this->lockedAssessmentIds())->select('id'))
            ->pluck('id')->all());
    }

    private function remember(string $key, callable $resolve): array
    {
        $key = 'sub_admin_content.'.$key;
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, $resolve());
        }

        return request()->attributes->get($key);
    }
}

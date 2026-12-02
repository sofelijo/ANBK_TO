<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

class BundleQuestionSelector
{
    /** Select whole bundles, in their authored order, while meeting the exact quotas. */
    public function select(Collection $candidates, int $count, array $rows = [], string $mode = 'automatic', bool $allowPartial = false): Collection
    {
        $candidates->loadMissing('storyGeneration');
        $limits = $rows === [] ? [$count] : array_map(fn ($row) => (int) $row['count'], $rows);
        $bucket = function (Question $question) use ($rows, $mode): ?int {
            if ($rows === []) {
                return 0;
            }
            foreach ($rows as $index => $row) {
                if ((int) $row['competency_id'] === (int) $question->competency_id
                    && ($mode !== 'blueprint' || ($row['type'] === $question->type->value && (int) $row['difficulty'] === (int) $question->difficulty))) {
                    return $index;
                }
            }

            return null;
        };
        $groups = $candidates->groupBy(fn (Question $question) => $question->story_generation_id !== null
            && data_get($question->metadata, 'generation_format', data_get($question->storyGeneration?->request_payload, 'format')) !== 'direct'
                ? 'bundle:'.$question->story_generation_id : 'question:'.$question->id);
        $generationIds = $candidates->pluck('story_generation_id')->filter()->unique();
        $fallbackIds = Question::query()->whereIn('story_generation_id', $generationIds)
            ->whereNull('superseded_by_id')->orderBy('id')->get(['id', 'story_generation_id'])->groupBy('story_generation_id');
        $units = [];
        foreach ($groups as $key => $group) {
            if (str_starts_with($key, 'bundle:')) {
                $first = $group->first();
                $expected = array_map('intval', data_get($first->storyGeneration?->result_payload, 'question_ids', []));
                if ($expected === []) {
                    $expected = ($fallbackIds[$first->story_generation_id] ?? collect())->pluck('id')->all();
                }
                if (count($expected) !== $group->count() || array_diff($expected, $group->pluck('id')->all()) !== []) {
                    continue;
                }
                $byId = $group->keyBy('id');
                $group = new Collection(array_map(fn ($id) => $byId[$id], $expected));
            }
            $cost = array_fill(0, count($limits), 0);
            foreach ($group as $question) {
                $index = $bucket($question);
                if ($index === null || ++$cost[$index] > $limits[$index]) {
                    continue 2;
                }
            }
            $units[] = ['questions' => $group, 'cost' => $cost];
        }

        // Include preferred (least-used) groups first; backtrack when bundle
        // sizes or mixed blueprint rows require a different exact combination.
        $suffix = [count($units) => array_fill(0, count($limits), 0)];
        for ($i = count($units) - 1; $i >= 0; $i--) {
            $suffix[$i] = array_map(fn ($a, $b) => $a + $b, $suffix[$i + 1], $units[$i]['cost']);
        }
        $failed = [];
        $choose = function (int $index, array $remaining) use (&$choose, &$failed, $suffix, $units): ?array {
            if (array_sum($remaining) === 0) {
                return [];
            }
            $key = $index.':'.implode(',', $remaining);
            if ($index >= count($units) || isset($failed[$key])) {
                return null;
            }
            foreach ($remaining as $bucket => $needed) {
                if ($needed > $suffix[$index][$bucket]) {
                    return null;
                }
            }
            $next = array_map(fn ($a, $b) => $a - $b, $remaining, $units[$index]['cost']);
            if (min($next) >= 0 && ($chosen = $choose($index + 1, $next)) !== null) {
                return [$index, ...$chosen];
            }
            if (($chosen = $choose($index + 1, $remaining)) !== null) {
                return $chosen;
            }
            $failed[$key] = true;

            return null;
        };
        $chosen = $choose(0, $limits);
        if ($chosen === null && $allowPartial) {
            $chosen = [];
            $remaining = $limits;
            foreach ($units as $index => $unit) {
                $next = array_map(fn ($a, $b) => $a - $b, $remaining, $unit['cost']);
                if (min($next) >= 0) {
                    $chosen[] = $index;
                    $remaining = $next;
                }
            }
        }
        if ($chosen === null) {
            throw ValidationException::withMessages(['assessment' => 'Jumlah atau komposisi soal belum dapat dipenuhi dengan bundel utuh. Sesuaikan jumlah soal atau tambahkan bundel lengkap ke bank soal.']);
        }
        $selected = new Collection;
        foreach ($chosen as $index) {
            $selected->push(...$units[$index]['questions']);
        }

        return $selected;
    }
}

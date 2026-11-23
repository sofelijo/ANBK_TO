<?php

namespace App\Services;

use App\Enums\QuestionStatus;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Collection;

class QuestionEditingAccess
{
    public function question(User $user, Question $question): bool
    {
        return $user->hasRole(UserRole::Admin)
            || $question->author_id === $user->id
            || ($user->hasRole(UserRole::Teacher)
                && in_array($question->status, [QuestionStatus::Review, QuestionStatus::Published], true)
                && $question->superseded_by_id === null);
    }

    public function bundle(User $user, AiGeneration $generation, Collection $questions): bool
    {
        return $user->hasRole(UserRole::Admin)
            || $generation->requested_by === $user->id
            || ($user->hasRole(UserRole::Teacher)
                && data_get($generation->request_payload, 'submission_mode') !== 'draft'
                && $questions->isNotEmpty()
                && $questions->every(fn (Question $question): bool => $this->question($user, $question)));
    }
}

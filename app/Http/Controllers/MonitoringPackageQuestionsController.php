<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Question;
use App\Services\StudentQuestionPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonitoringPackageQuestionsController extends Controller
{
    public function __invoke(Request $request, Assessment $assessment, StudentQuestionPresenter $presenter): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasRole(UserRole::Admin, UserRole::Operator), 403);
        if (! $user->hasRole(UserRole::Admin)) {
            $school = $user->school;
            abort_unless($school && $school->npsn, 403);
            abort_unless(
                $assessment->schedules()->where('school_npsn', $school->npsn)->exists()
                    || $assessment->attempts()->whereHas('student', fn ($students) => $students->where('school_id', $school->id))->exists(),
                404,
            );
            abort_unless($assessment->status === AssessmentStatus::Published, 403, 'Paket belum diterbitkan.');
            abort_unless($assessment->reviewIsReleased(), 403, 'Soal paket dapat diunduh setelah pembahasan dirilis.');
        }
        $questions = $assessment->questions()->with(['options', 'competency.subject'])->get();
        abort_if($questions->isEmpty(), 422, 'Paket belum memiliki soal.');

        return response()->json([
            'title' => $assessment->title,
            'questions' => $questions->values()->map(fn (Question $question, int $index): array => $presenter->present($question, $index)),
        ])->header('Cache-Control', 'private, no-store');
    }
}

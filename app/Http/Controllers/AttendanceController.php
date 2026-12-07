<?php

namespace App\Http\Controllers;

use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Models\Attempt;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class AttendanceController extends Controller
{
    public function __invoke(Request $request): Response
    {
        abort_unless($request->user()->hasRole(UserRole::Operator), 403);
        $school = $request->user()->school()->firstOrFail();
        $attempts = Attempt::withoutGlobalScope('current')
            ->where('status', AttemptStatus::Submitted)
            ->whereHas('student', fn ($query) => $query->where('school_id', $school->id))
            ->whereHas('schedule', fn ($query) => $query->whereNotNull('school_npsn')->where('school_npsn', $school->npsn))
            ->with(['student:id,name,student_identifier', 'schedule', 'assessment:id,title,subject_id', 'assessment.subject:id,name'])
            ->get();

        $groups = $attempts->groupBy(function (Attempt $attempt): string {
            $schedule = $attempt->schedule;

            return implode('|', [
                $schedule->scheduled_date->toDateString(), $schedule->session_number,
                $schedule->starts_at->timestamp, $schedule->ends_at->timestamp,
                $attempt->assessment->subject_id ? 'subject:'.$attempt->assessment->subject_id : 'assessment:'.$attempt->assessment_id,
            ]);
        })->map(function (Collection $attempts, string $key): array {
            $first = $attempts->first();
            $schedule = $first->schedule;

            return [
                'id' => $key,
                'date' => $schedule->scheduled_date->toDateString(),
                'dateLabel' => $schedule->scheduled_date->locale('id')->translatedFormat('l, j F Y'),
                'sessionNumber' => $schedule->session_number,
                'timeLabel' => $schedule->starts_at->timezone(config('app.timezone'))->format('H:i').' - '.$schedule->ends_at->timezone(config('app.timezone'))->format('H:i').' WIB',
                'subject' => $first->assessment->subject?->name ?? $first->assessment->title,
                'packages' => $attempts->pluck('assessment.title')->unique()->sort()->values()->all(),
                'students' => $attempts->unique('user_id')->sortBy(fn (Attempt $attempt) => mb_strtolower($attempt->student->name))
                    ->map(fn (Attempt $attempt): array => [
                        'name' => $attempt->student->name,
                        'nisn' => $attempt->student->student_identifier,
                    ])->values()->all(),
            ];
        })->sortBy([['date', 'asc'], ['sessionNumber', 'asc'], ['subject', 'asc']])->values();

        return Inertia::render('Attendance/Index', [
            'school' => $school->only(['name', 'npsn']),
            'groups' => $groups,
            'unscheduledCompletedCount' => Attempt::withoutGlobalScope('current')
                ->where('status', AttemptStatus::Submitted)->whereNull('assessment_schedule_id')
                ->whereHas('student', fn ($query) => $query->where('school_id', $school->id))->count(),
        ]);
    }
}

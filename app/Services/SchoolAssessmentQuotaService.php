<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\ScheduleQuotaRequest;
use App\Models\School;
use App\Models\User;

class SchoolAssessmentQuotaService
{
    public function summary(School $school, Assessment $assessment): array
    {
        $students = User::query()->where('school_id', $school->id)
            ->where('role', UserRole::Student)->where('is_active', true)
            ->where('grade_level', $assessment->grade_level)->count();
        $additional = (int) ScheduleQuotaRequest::query()->where('school_id', $school->id)
            ->where('assessment_id', $assessment->id)->where('status', 'approved')->sum('approved_count');
        // Include past sessions: a finished session does not replenish a package's quota.
        $reserved = (int) AssessmentSchedule::query()->where('school_npsn', $school->npsn)
            ->where('assessment_id', $assessment->id)->sum('student_count');

        return [
            'assessment_id' => $assessment->id, 'school_npsn' => $school->npsn,
            'active_students' => $students, 'additional' => $additional,
            'limit' => $students + $additional, 'reserved' => $reserved,
            'remaining' => max(0, $students + $additional - $reserved),
        ];
    }
}

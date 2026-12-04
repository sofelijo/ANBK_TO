<?php

namespace App\Services;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\AssessmentSchedule;
use App\Models\School;
use App\Models\User;

class StudentLoginAccess
{
    public function denialMessage(User $student): ?string
    {
        if (! $student->hasRole(UserRole::Student) || ! $student->student_login_restricted) {
            return null;
        }

        // One lookup per restricted request, including autosave; never reuse a
        // cached decision after a schedule or school assignment changes.
        $schedule = AssessmentSchedule::query()->whereKey($student->student_login_schedule_id)
            ->whereIn('school_npsn', School::query()->whereKey($student->school_id)->whereNotNull('npsn')->select('npsn'))
            ->whereHas('assessment', fn ($query) => $query->where('status', AssessmentStatus::Published)
                ->where('grade_level', $student->grade_level))->first();
        if (! $schedule) {
            return 'Akun ini dibatasi ke sesi sekolah tertentu. Sesi belum tersedia atau sudah dibatalkan. Hubungi operator sekolah.';
        }

        if ($schedule->starts_at->lte(now()) && $schedule->ends_at->gt(now())) {
            return null;
        }

        $start = $schedule->starts_at->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i');
        $end = $schedule->ends_at->copy()->setTimezone('Asia/Jakarta')->format('d/m/Y H:i');

        return "Akun ini hanya dapat login pada sesi {$schedule->session_number}, {$start}–{$end} WIB. Hubungi operator sekolah jika perlu mengubah sesi.";
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\Attempt;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_only_contains_finished_students_from_the_operators_school_per_session_and_subject(): void
    {
        $school = School::create(['name' => 'SD Contoh TOA', 'npsn' => '00000001']);
        $other = School::create(['name' => 'SD Lain TOA', 'npsn' => '00000002']);
        $operator = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Operator]);
        $subject = Subject::create(['name' => 'Bahasa Indonesia', 'code' => 'TOA-BIND']);
        $math = Subject::create(['name' => 'Matematika', 'code' => 'TOA-MTK']);
        $assessment = Assessment::create(['created_by' => $operator->id, 'subject_id' => $subject->id, 'title' => 'Paket TOA Bahasa', 'grade_level' => 6, 'duration_minutes' => 90, 'status' => 'published']);
        $schedule = AssessmentSchedule::create(['assessment_id' => $assessment->id, 'school_npsn' => $school->npsn, 'scheduled_date' => '2026-12-07', 'session_number' => 1, 'student_count' => 10, 'starts_at' => '2026-12-07 07:00', 'ends_at' => '2026-12-07 08:30', 'created_by' => $operator->id]);
        $student = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student, 'name' => 'Siswa Selesai', 'student_identifier' => '0012345678']);
        $make = fn (array $overrides = []) => Attempt::create(['public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id, 'assessment_schedule_id' => $schedule->id, 'user_id' => $student->id, 'status' => 'submitted', 'started_at' => '2026-12-07 07:10', 'submitted_at' => '2026-12-08 09:00', ...$overrides]);
        $make();
        $make(['archive_slot' => 1]);
        foreach (['in_progress', 'processing'] as $status) {
            $pending = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
            $make(['user_id' => $pending->id, 'status' => $status]);
        }
        $foreign = User::factory()->create(['school_id' => $other->id, 'role' => UserRole::Student]);
        $foreignSchedule = $schedule->replicate();
        $foreignSchedule->school_npsn = $other->npsn;
        $foreignSchedule->save();
        $make(['user_id' => $foreign->id, 'assessment_schedule_id' => $foreignSchedule->id]);
        $make(['user_id' => $foreign->id, 'archive_slot' => 1]);
        $make(['assessment_schedule_id' => $foreignSchedule->id, 'archive_slot' => 2]);
        $second = $schedule->replicate();
        $second->fill(['session_number' => 2, 'starts_at' => '2026-12-07 09:00', 'ends_at' => '2026-12-07 10:30']);
        $second->save();
        $make(['assessment_schedule_id' => $second->id, 'archive_slot' => 3]);
        $mathPackage = $assessment->replicate();
        $mathPackage->fill(['subject_id' => $math->id, 'title' => 'Paket TOA Matematika']);
        $mathPackage->save();
        $mathSchedule = $schedule->replicate();
        $mathSchedule->assessment_id = $mathPackage->id;
        $mathSchedule->save();
        $make(['assessment_id' => $mathPackage->id, 'assessment_schedule_id' => $mathSchedule->id]);
        $make(['assessment_schedule_id' => null, 'archive_slot' => 4]);
        $alternative = $assessment->replicate();
        $alternative->title = 'Paket TOA Bahasa B';
        $alternative->save();
        $alternativeSchedule = $schedule->replicate();
        $alternativeSchedule->assessment_id = $alternative->id;
        $alternativeSchedule->save();
        $make(['assessment_id' => $alternative->id, 'assessment_schedule_id' => $alternativeSchedule->id]);
        $historical = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student, 'name' => 'Zara Riwayat', 'student_identifier' => '0099999999']);
        $make(['user_id' => $historical->id, 'archive_slot' => 1]);
        $make(['user_id' => $historical->id, 'status' => 'in_progress']);

        $this->actingAs($operator)->get(route('attendance.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')->where('school.npsn', '00000001')->has('groups', 3)
            ->where('groups.0.date', '2026-12-07')->where('groups.0.dateLabel', 'Senin, 7 Desember 2026')
            ->where('groups.0.subject', 'Bahasa Indonesia')->where('groups.0.sessionNumber', 1)
            ->has('groups.0.students', 2)->has('groups.0.packages', 2)->where('groups.0.students.1.name', 'Zara Riwayat')->where('groups.0.students.0.name', 'Siswa Selesai')->where('groups.0.students.0.nisn', '0012345678')
            ->where('groups.1.subject', 'Matematika')->where('groups.1.sessionNumber', 1)
            ->where('groups.2.subject', 'Bahasa Indonesia')->where('groups.2.sessionNumber', 2)
            ->where('unscheduledCompletedCount', 1)->missing('groups.0.students.0.score'));
    }

    public function test_operator_without_completed_sessions_sees_an_empty_attendance_list(): void
    {
        $school = School::create(['name' => 'SD TOA Belum Mulai', 'npsn' => '00000003']);
        $operator = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Operator]);
        $this->actingAs($operator)->get(route('attendance.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')->has('groups', 0)->where('unscheduledCompletedCount', 0));
    }

    public function test_only_operators_can_access_attendance(): void
    {
        foreach ([UserRole::Admin, UserRole::SubAdmin, UserRole::Teacher, UserRole::Student] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route('attendance.index'))->assertForbidden();
        }
    }
}

<?php

namespace Tests\Feature;

use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SubAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private function subAdmin(): User
    {
        return User::factory()->create(['role' => UserRole::SubAdmin, 'school_id' => null, 'is_active' => true, 'approved_at' => now()]);
    }

    public function test_admin_can_create_sub_admin_without_school_and_assign_role_to_existing_user(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Sub Admin TOA', 'email' => 'subadmin@example.com', 'password' => 'password123',
            'role' => 'sub_admin', 'school_id' => null,
        ])->assertSessionHasNoErrors();
        $subAdmin = User::where('email', 'subadmin@example.com')->firstOrFail();
        $this->assertSame(UserRole::SubAdmin, $subAdmin->role);
        $this->assertNull($subAdmin->school_id);
        $this->assertTrue($subAdmin->is_active);
        $teacher = User::factory()->create(['role' => UserRole::Teacher]);
        $this->patch(route('admin.users.update', $teacher), [
            'name' => $teacher->name, 'email' => $teacher->email, 'school_id' => null, 'role' => 'sub_admin',
        ])->assertSessionHasNoErrors();
        $this->assertSame(UserRole::SubAdmin, $teacher->fresh()->role);
    }

    public function test_sub_admin_can_read_admin_pages_and_data_across_schools(): void
    {
        $subAdmin = $this->subAdmin();
        $schools = collect([School::create(['name' => 'Sekolah Satu', 'npsn' => '10000101']), School::create(['name' => 'Sekolah Dua', 'npsn' => '10000102'])]);
        foreach ($schools as $school) {
            User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student]);
        }
        $this->actingAs($subAdmin)->get(route('admin.users.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('users.data', 3)->where('auth.user.role', 'sub_admin'));
        $this->get(route('school.students.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('students.data', 2));
        foreach (['dashboard', 'admin.school-subdistricts.index', 'admin.ai-quotas.edit', 'admin.question-types.edit',
            'admin.indonesian-bundles.edit', 'admin.verification-setting.edit', 'admin.teacher-questions.index',
            'admin.teacher-verifications.index', 'school.edit', 'schedules.index', 'schedules.quota.index', 'retakes.index',
            'monitoring.index', 'subjects.index', 'competencies.index', 'question-types.index',
            'assessments.index', 'reports.index', 'teacher-chat.index', 'censored-words.index'] as $name) {
            $this->get(route($name))->assertOk();
        }
    }

    public function test_other_role_protected_mutations_are_denied_even_with_direct_requests(): void
    {
        $this->actingAs($this->subAdmin());
        $this->assertSame(['schedules.quota.review', 'retakes.review'], config('permissions.sub_admin_write_routes'));
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            if (in_array($route->getName(), ['schedules.quota.review', 'retakes.review'], true)) {
                continue;
            }
            if (! collect($route->gatherMiddleware())->contains(fn ($middleware) => str_starts_with($middleware, 'role:'))) {
                continue;
            }
            foreach (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) as $method) {
                $uri = preg_replace('/\{[^}]+\}/', '999999', $route->uri());
                $this->assertContains($this->call($method, '/'.$uri)->status(), [403, 404]);
                $checked++;
            }
        }
        $this->assertGreaterThan(50, $checked);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_reading_student_chat_does_not_create_room(): void
    {
        $student = User::factory()->create(['role' => UserRole::Student]);
        $this->actingAs($this->subAdmin())->get(route('teacher-chat.show', $student))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('room.id', null)->has('messages', 0));
        $this->assertDatabaseCount('chat_rooms', 0);
        $this->get(route('student-chat.show'))->assertForbidden();
    }

    public function test_sub_admin_cannot_read_private_drafts_or_expired_attempts(): void
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '10000103']);
        $teacher = User::factory()->create(['role' => UserRole::Teacher, 'school_id' => $school->id]);
        $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
        $subject = Subject::create(['code' => 'BIND', 'name' => 'Bahasa Indonesia', 'school_id' => $school->id]);
        $competency = Competency::create(['subject_id' => $subject->id, 'code' => 'BIND-TOA', 'name' => 'Memahami bacaan', 'domain' => 'Informasi', 'grade_level' => 6]);
        $question = Question::create([
            'author_id' => $teacher->id, 'competency_id' => $competency->id, 'type' => 'single_choice',
            'status' => 'draft', 'prompt' => 'Pilih informasi yang benar.', 'difficulty' => 1, 'grade_level' => 6,
        ]);
        $assessment = Assessment::create(['created_by' => $teacher->id, 'title' => 'Paket TOA', 'grade_level' => 6, 'duration_minutes' => 60, 'status' => 'draft']);
        $attempt = Attempt::create([
            'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id,
            'user_id' => $student->id, 'status' => AttemptStatus::InProgress, 'started_at' => now()->subDay(),
        ]);
        $this->actingAs($this->subAdmin())->get(route('questions.show', $question))->assertNotFound();
        $this->get(route('assessments.show', $assessment))->assertNotFound();
        $this->get(route('subjects.index'))->assertInertia(fn (Assert $page) => $page->has('subjects', 1));
        $this->get(route('attempts.show', $attempt->public_id))->assertNotFound();
        $this->assertSame(AttemptStatus::InProgress, $attempt->fresh()->status);
        $this->patch(route('admin.users.update', $teacher), ['role' => 'admin'])->assertForbidden();
        $this->assertSame(UserRole::Teacher, $teacher->fresh()->role);
    }

    public function test_all_question_content_stays_hidden_from_sub_admin_even_after_release(): void
    {
        // Keep content permissions independent of the one-off December peak-access restriction.
        $this->travelTo(now()->setDate(2026, 11, 20)->setTime(8, 0));
        $school = School::create(['name' => 'Sekolah Rilis TOA', 'npsn' => '10000104']);
        $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
        $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id]);
        $subject = Subject::create(['code' => 'MTK', 'name' => 'Matematika', 'school_id' => $school->id]);
        $competency = Competency::create(['subject_id' => $subject->id, 'code' => 'MTK-RILIS', 'name' => 'Bilangan', 'domain' => 'Bilangan', 'grade_level' => 6]);
        $generation = AiGeneration::create([
            'school_id' => $school->id, 'requested_by' => $admin->id, 'type' => 'story_questions', 'status' => 'completed',
            'provider' => 'test', 'model' => 'test', 'input_hash' => hash('sha256', 'toa-release-test'), 'request_payload' => ['format' => 'direct'],
            'result_payload' => ['story' => 'STIMULUS RAHASIA TOA'],
        ]);
        $question = Question::create([
            'author_id' => $admin->id, 'competency_id' => $competency->id, 'story_generation_id' => $generation->id,
            'type' => 'single_choice', 'status' => 'published', 'prompt' => 'SOAL RAHASIA TOA',
            'stimulus' => 'STIMULUS RAHASIA TOA', 'explanation' => 'PEMBAHASAN RAHASIA TOA', 'difficulty' => 1, 'grade_level' => 6,
        ]);
        $assessment = Assessment::create([
            'created_by' => $admin->id, 'title' => 'Paket Bersama Terkunci', 'grade_level' => 6,
            'duration_minutes' => 60, 'status' => 'published', 'ends_at' => now()->addHour(),
            'settings' => ['type' => 'together', 'review_release_at' => now()->addHours(2)->toIso8601String()],
        ]);
        $assessment->questions()->attach($question, ['position' => 1, 'points' => 1]);
        $regular = Assessment::create(['created_by' => $admin->id, 'title' => 'Paket Biasa', 'grade_level' => 6, 'duration_minutes' => 60, 'status' => 'published']);
        $regular->questions()->attach($question, ['position' => 1, 'points' => 1]);
        $attempt = Attempt::create([
            'public_id' => (string) Str::uuid(), 'assessment_id' => $assessment->id,
            'user_id' => $student->id, 'status' => AttemptStatus::Submitted,
            'started_at' => now()->subHour(), 'submitted_at' => now(),
        ]);
        $revision = $question->replicate();
        $revision->fill(['story_generation_id' => null, 'revision_of_id' => $question->id])->save();
        $candidate = $question->replicate();
        $candidate->fill(['story_generation_id' => null])->save();
        $assessment->update(['settings' => [...$assessment->settings, 'candidate_question_ids' => [$candidate->id]]]);
        $snapshotOnly = $question->replicate();
        $snapshotOnly->fill(['story_generation_id' => null])->save();
        $attempt->questions()->attach($snapshotOnly, ['position' => 1, 'points' => 1]);
        $subAdmin = $this->subAdmin();
        $this->actingAs($subAdmin);
        foreach ([$revision, $candidate, $snapshotOnly] as $protectedQuestion) {
            $this->get(route('questions.show', $protectedQuestion))->assertNotFound();
        }
        $this->get(route('assessments.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assessments', fn ($packages) => collect($packages)->firstWhere('id', $assessment->id)['content_locked'] === true));
        foreach (['assessments.show', 'assessments.edit', 'assessments.preview'] as $route) {
            $this->get(route($route, $assessment))->assertNotFound();
        }
        $this->get(route('assessments.preview.result', [$assessment, (string) Str::uuid()]))->assertNotFound();
        $this->get(route('questions.show', $question))->assertNotFound();
        $this->get(route('questions.edit', $question))->assertNotFound();
        $this->get(route('story-questions.show', $generation))->assertNotFound();
        $this->get(route('attempts.show', $attempt->public_id))->assertNotFound();
        $this->get(route('attempts.result', $attempt->public_id))->assertNotFound();
        $this->get(route('questions.index'))->assertNotFound()->assertDontSee('SOAL RAHASIA TOA')
            ->assertDontSee('Sub Admin')->assertDontSee('kunci jawaban');
        $this->get(route('assessments.show', $regular))->assertNotFound()->assertDontSee('SOAL RAHASIA TOA');
        $this->get(route('assessments.create'))->assertNotFound()->assertDontSee('SOAL RAHASIA TOA');
        $this->get(route('reports.index', ['assessment_id' => $assessment->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 0));
        $this->get(route('monitoring.index', ['school_id' => $school->id, 'assessment_id' => $assessment->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('monitor', null)->where('aiAnalysis', null));
        // Admin retains full access while the same content is locked for Sub Admin.
        $this->actingAs($admin)->get(route('questions.show', $question))->assertOk();
        $this->get(route('assessments.show', $assessment))->assertOk();
        $this->travel(61)->minutes();
        $this->actingAs($subAdmin)->get(route('assessments.show', $assessment))->assertNotFound();
        $this->travel(59)->minutes();
        $this->get(route('assessments.show', $assessment))->assertNotFound();
        $this->get(route('questions.show', $question))->assertNotFound();
        // Reusing the question in a second locked package keeps it protected.
        $regular->update(['ends_at' => now()->addDay(), 'settings' => ['type' => 'together']]);
        $this->get(route('questions.show', $question))->assertNotFound();
        $regular->update(['ends_at' => null]);
        $this->travel(2)->days();
        $this->get(route('questions.show', $question))->assertNotFound();
    }

    public function test_questions_without_packages_are_hidden_in_every_status_and_generation_payloads_are_hidden(): void
    {
        $school = School::create(['name' => 'Sekolah Akses TOA', 'npsn' => '10000105']);
        $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
        $subject = Subject::create(['code' => 'MTK', 'name' => 'Matematika']);
        $competency = Competency::create(['subject_id' => $subject->id, 'code' => 'MTK-TOA', 'name' => 'Bilangan', 'domain' => 'Bilangan', 'grade_level' => 6]);
        $questions = collect(['draft', 'review', 'published', 'archived'])->map(fn ($status) => Question::create([
            'author_id' => $admin->id, 'competency_id' => $competency->id, 'type' => 'single_choice',
            'status' => $status, 'prompt' => 'SOAL TERBATAS TOA', 'difficulty' => 1, 'grade_level' => 6,
        ]));
        $generation = AiGeneration::create([
            'school_id' => $admin->school_id, 'requested_by' => $admin->id, 'type' => 'story_questions', 'status' => 'completed',
            'provider' => 'test', 'model' => 'test', 'input_hash' => hash('sha256', 'toa-hidden-generation'),
            'request_payload' => ['format' => 'direct'], 'result_payload' => ['story' => 'STIMULUS TERBATAS TOA'],
        ]);

        $this->actingAs($this->subAdmin());
        config(['permissions.sub_admin_write_routes' => ['questions.update-status']]);
        foreach ($questions as $question) {
            $this->get(route('questions.show', $question))->assertNotFound();
            $this->get(route('questions.edit', $question))->assertNotFound();
            $this->post(route('questions.update-status', $question), ['status' => 'published'])->assertNotFound();
        }
        foreach (['questions.index', 'questions.create', 'questions.import.create', 'questions.import.template',
            'manual-story-bundles.create', 'json-questions.create', 'story-questions.create', 'ai-questions.create'] as $name) {
            $this->get(route($name))->assertNotFound();
        }
        foreach (['story-questions.show', 'ai-questions.show'] as $name) {
            $this->get(route($name, $generation))->assertNotFound();
        }
        $this->assertSame(0, Question::query()->count());
        $this->assertSame(0, AiGeneration::query()->count());
        $this->get(route('assessments.index'))->assertOk()->assertDontSee('SOAL TERBATAS TOA');
        $this->actingAs($admin);
        $this->assertSame(4, Question::query()->count());
        $this->assertSame(1, AiGeneration::query()->count());
        foreach ($questions as $question) {
            $this->get(route('questions.show', $question))->assertOk();
        }
    }

    public function test_sub_admin_can_log_in_change_own_password_and_log_out_but_cannot_delete_account(): void
    {
        $subAdmin = $this->subAdmin();
        $this->post(route('login'), ['email' => $subAdmin->email, 'password' => 'password'])->assertRedirect(route('dashboard', absolute: false));
        $this->put(route('password.update'), ['current_password' => 'password', 'password' => 'newpassword123', 'password_confirmation' => 'newpassword123'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('newpassword123', $subAdmin->fresh()->password));
        $this->delete(route('profile.destroy'), ['password' => 'newpassword123'])->assertForbidden();
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_explicit_future_permission_only_unlocks_named_route(): void
    {
        $this->actingAs($this->subAdmin());
        config(['permissions.sub_admin_write_routes' => ['admin.verification-setting.update']]);
        $this->patch(route('admin.verification-setting.update'), ['required_verifications' => 3])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('application_settings', ['value' => '3']);
        $this->patch(route('admin.ai-quotas.update'), [])->assertForbidden();
    }
}

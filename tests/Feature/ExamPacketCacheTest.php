<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\AttemptStatus;
use App\Enums\UserRole;
use App\Jobs\GenerateAttemptSummary;
use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\ExamPacketDownloads;
use App\Services\ExamPacketService;
use App\Services\QuestionOrderService;
use App\Services\QuestionSnapshotService;
use App\Services\StudentQuestionPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExamPacketCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['cache.stores.array.serialize' => true]);
        Cache::purge('array');
    }

    public function test_prepared_ciphertext_contains_only_student_fields_and_is_reused_without_hydrating_questions(): void
    {
        [$student, $assessment] = $this->scenario();
        $service = app(ExamPacketService::class);
        $packet = $service->packet($assessment);
        $this->assertNotNull($packet);
        $bytes = Storage::disk('public')->get($packet['path']);
        $this->assertStringNotContainsString('SOAL TOA', $bytes);
        $base = $this->decode($packet['descriptor']);
        $this->assertCount(5, $base['questions']);
        $json = json_encode($base);
        foreach (['is_correct', 'explanation', 'accepted_answers', 'correct_column_id', 'correct_count', 'response', 'KUNCI-TOA'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $again = $service->packet($assessment);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertSame($packet, $again);
        $this->assertCount(1, $queries, 'A warm read only checks snapshot fingerprints.');
        $this->assertStringNotContainsString('question_options', $queries[0]['query']);
    }

    public function test_packet_personalization_matches_existing_question_and_option_shuffling_for_every_question_type(): void
    {
        [$student, $assessment] = $this->scenario();
        $packet = app(ExamPacketService::class)->packet($assessment);
        foreach (range(1, 5) as $index) {
            $shuffle = $index % 2 === 1;
            $assessment->settings = ['selection_mode' => 'manual', 'shuffle_questions' => $shuffle, 'shuffle_options' => $shuffle];
            $attempt = new Attempt(['public_id' => 'toa-student-'.$index]);
            $attempt->setRelation('assessment', $assessment);
            $manifest = app(ExamPacketService::class)->personalized($packet, $attempt);
            $base = collect($this->decode($manifest)['questions'])->keyBy('id');
            $questions = $assessment->questions()->with(['options', 'competency.subject'])->get();
            $ordered = $shuffle ? app(QuestionOrderService::class)->shuffle($questions, $attempt->public_id) : $questions;
            $expected = $ordered->values()->map(fn ($question, $i) => app(StudentQuestionPresenter::class)->present($question, $i, $attempt->public_id, $shuffle));
            $expected = json_decode(json_encode($expected), true);
            $actual = [];
            foreach ($manifest['order'] as $i => $id) {
                $row = $base[$id];
                $row['position'] = $i + 1;
                $row['response'] = null;
                $order = $manifest['choices'][$id];
                $options = collect($row['options'])->keyBy('id');
                $row['options'] = array_map(fn ($optionId, $j) => [...$options[$optionId], 'label' => $row['numbered_options'] ? (string) ($j + 1) : chr(65 + $j)], $order['options'], array_keys($order['options']));
                if ($row['matching']) {
                    $rights = collect($row['matching']['right_items'])->keyBy('id');
                    $row['matching']['right_items'] = array_map(fn ($right) => $rights[$right], $order['matching']);
                }
                if ($row['matrix']) {
                    $columns = collect($row['matrix']['columns'])->keyBy('id');
                    $row['matrix']['columns'] = array_map(fn ($column) => $columns[$column], $order['matrix']);
                }
                $actual[] = $row;
            }
            $this->assertEquals($expected, $actual);
        }
    }

    public function test_preparation_and_optimized_exam_keep_responses_private_and_submit_scores_by_ids(): void
    {
        Queue::fake([GenerateAttemptSummary::class]);
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->get(route('attempts.prepare', $assessment))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('packet.hash')->has('packet.slotUrl'));
        $this->post(route('attempts.start', $assessment))->assertSessionHasNoErrors();
        $attempt = Attempt::sole();
        $question = $assessment->questions()->where('type', 'single_choice')->firstOrFail();
        $correct = $question->options()->where('is_correct', true)->firstOrFail();
        $this->putJson(route('attempts.answers.batch', $attempt->public_id), ['answers' => [[
            'question_id' => $question->id, 'expected_version' => 0, 'response' => ['option_ids' => [$correct->id]],
        ]]])->assertOk();
        $this->get(route('attempts.show', $attempt->public_id), ['X-TOA-Packet' => '1'])->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('attempt.questions', 0)
                ->has('attempt.packet.order', 5)->where('attempt.responses.'.$question->id.'.option_ids.0', $correct->id))
            ->assertDontSee('SOAL TOA');
        $this->get(route('attempts.show', $attempt->public_id), ['X-TOA-Packet' => '0'])->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('attempt.questions', 5)->where('attempt.packet', null));
        $this->post(route('attempts.submit', $attempt->public_id), ['answer_versions' => [$question->id => 1]])->assertSessionHasNoErrors();
        $this->assertSame(AttemptStatus::Submitted, $attempt->fresh()->status);
        $this->assertGreaterThan(0, (float) $attempt->fresh()->score);
    }

    public function test_revising_a_package_changes_version_but_does_not_change_an_existing_attempt(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::sole();
        $old = app(ExamPacketService::class)->packet($attempt);
        $question = $assessment->questions()->firstOrFail();
        $snapshot = app(QuestionSnapshotService::class)->forQuestion($question);
        $snapshot['prompt'] = 'SOAL TOA versi baru';
        $assessment->questions()->updateExistingPivot($question->id, ['snapshot' => json_encode($snapshot)]);
        $new = app(ExamPacketService::class)->packet($assessment);
        $this->assertNotSame($old['descriptor']['hash'], $new['descriptor']['hash']);
        $this->assertSame($old['descriptor']['hash'], app(ExamPacketService::class)->packet($attempt)['descriptor']['hash']);
        $this->assertCount(2, Storage::disk('public')->allFiles('exam-packets'));
        $this->assertStringContainsString('versi baru', json_encode($this->decode($new['descriptor'])));
        $this->assertStringNotContainsString('versi baru', json_encode($this->decode($old['descriptor'])));
    }

    public function test_download_leases_are_bounded_owned_and_expire_without_touching_answers(): void
    {
        config(['exam_packets.max_downloads' => 2]);
        $downloads = app(ExamPacketDownloads::class);
        $first = $downloads->acquire(1, str_repeat('a', 64));
        $this->assertNotNull($first);
        $this->assertSame($first, $downloads->acquire(1, str_repeat('a', 64)));
        $this->assertNotNull($downloads->acquire(2, str_repeat('a', 64)));
        $this->assertNull($downloads->acquire(3, str_repeat('a', 64)));
        $downloads->release(3, $first);
        $this->assertNull($downloads->acquire(3, str_repeat('a', 64)));
        $downloads->release(1, $first);
        $this->assertNotNull($downloads->acquire(3, str_repeat('a', 64)));
        $this->travel(46)->seconds();
        $this->assertNotNull($downloads->acquire(4, str_repeat('a', 64)));
    }

    public function test_packet_slots_recheck_schedule_grade_ownership_and_version(): void
    {
        [$student, $assessment] = $this->scenario();
        $packet = app(ExamPacketService::class)->packet($assessment)['descriptor'];
        $url = route('exam-packets.assessment-slot', $assessment);
        $this->actingAs($student)->postJson($url, ['hash' => $packet['hash']])->assertOk()->assertJsonStructure(['lease']);
        $this->postJson($url, ['hash' => str_repeat('a', 64)])->assertStatus(409);
        $assessment->update(['grade_level' => 9]);
        $this->postJson($url, ['hash' => $packet['hash']])->assertNotFound();
        $assessment->update(['grade_level' => 6, 'starts_at' => now()->addHour()]);
        $this->postJson($url, ['hash' => $packet['hash']])->assertForbidden();
        $assessment->update(['starts_at' => null, 'settings' => ['type' => 'together']]);
        $this->postJson($url, ['hash' => $packet['hash']])->assertForbidden();
    }

    public function test_adaptive_selection_and_disabled_cache_keep_the_existing_flow(): void
    {
        [$student, $assessment] = $this->scenario();
        $assessment->update(['settings' => ['selection_mode' => 'random', 'question_count' => 2]]);
        $this->assertNull(app(ExamPacketService::class)->packet($assessment));
        $assessment->update(['settings' => ['selection_mode' => 'manual']]);
        config(['exam_packets.enabled' => false]);
        $this->assertNull(app(ExamPacketService::class)->packet($assessment));
    }

    public function test_warm_command_and_cache_rebuild_produce_the_same_immutable_ciphertext(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->artisan('exams:cache-packets', ['--assessment' => [$assessment->id]])->assertSuccessful();
        $first = app(ExamPacketService::class)->packet($assessment);
        Cache::flush();
        $second = app(ExamPacketService::class)->packet($assessment);
        $this->assertSame($first['descriptor'], $second['descriptor']);
        $this->assertCount(1, Storage::disk('public')->allFiles('exam-packets'));
    }

    public function test_another_student_cannot_obtain_a_download_lease_for_an_existing_attempt(): void
    {
        [$student, $assessment] = $this->scenario();
        $this->actingAs($student)->post(route('attempts.start', $assessment));
        $attempt = Attempt::sole();
        $packet = app(ExamPacketService::class)->packet($attempt)['descriptor'];
        $other = User::factory()->create(['role' => UserRole::Student, 'school_id' => $student->school_id, 'grade_level' => 6]);
        $this->actingAs($other)->postJson(route('exam-packets.attempt-slot', $attempt->public_id), ['hash' => $packet['hash']])->assertNotFound();
    }

    private function decode(array $descriptor): array
    {
        $bytes = Storage::disk('public')->get(substr($descriptor['url'], strlen('/storage/')));
        $plaintext = openssl_decrypt(substr($bytes, 0, -16), 'aes-256-gcm', base64_decode($descriptor['key']), OPENSSL_RAW_DATA,
            base64_decode($descriptor['iv']), substr($bytes, -16), $descriptor['version']);
        $this->assertIsString($plaintext);
        $this->assertSame($descriptor['version'], hash('sha256', $plaintext));

        return json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
    }

    private function scenario(): array
    {
        $school = School::create(['name' => 'Sekolah TOA', 'npsn' => '10009991']);
        $teacher = User::factory()->create(['role' => UserRole::Teacher, 'school_id' => $school->id]);
        $student = User::factory()->create(['role' => UserRole::Student, 'school_id' => $school->id, 'grade_level' => 6]);
        $subject = Subject::create(['name' => 'Bahasa Indonesia', 'code' => 'BIND']);
        $competency = Competency::create(['school_id' => $school->id, 'subject_id' => $subject->id, 'code' => 'TOA-CACHE', 'name' => 'Memahami bacaan', 'domain' => 'Literasi', 'grade_level' => 6]);
        $assessment = Assessment::create(['created_by' => $teacher->id, 'title' => 'Paket TOA', 'grade_level' => 6, 'duration_minutes' => 60,
            'status' => AssessmentStatus::Published, 'settings' => ['selection_mode' => 'manual', 'shuffle_questions' => true, 'shuffle_options' => true]]);
        foreach (['single_choice', 'multiple_choice', 'short_answer', 'matching', 'category_matrix'] as $i => $type) {
            $question = Question::create(['author_id' => $teacher->id, 'competency_id' => $competency->id, 'type' => $type, 'status' => 'published',
                'prompt' => 'SOAL TOA '.$type, 'explanation' => 'KUNCI-TOA', 'grade_level' => 6, 'difficulty' => 1,
                'metadata' => ['story_generation_id' => $i < 2 ? 88 : null, 'generation_format' => 'story', 'accepted_answers' => ['KUNCI-TOA'],
                    'matching_pairs' => [['left_id' => 'l1', 'left' => 'Kiri 1', 'right_id' => 'r1', 'right' => 'Kanan 1'], ['left_id' => 'l2', 'left' => 'Kiri 2', 'right_id' => 'r2', 'right' => 'Kanan 2']],
                    'matrix_columns' => [['id' => 'true', 'label' => 'Benar'], ['id' => 'false', 'label' => 'Salah']],
                    'matrix_rows' => [['id' => 'row1', 'statement' => 'Pernyataan', 'correct_column_id' => 'true']],
                ]]);
            if (in_array($type, ['single_choice', 'multiple_choice'])) {
                $question->options()->createMany([
                    ['label' => 'A', 'content' => 'Pilihan satu', 'is_correct' => true, 'position' => 1],
                    ['label' => 'B', 'content' => 'Pilihan dua', 'is_correct' => false, 'position' => 2],
                ]);
            }
            $assessment->questions()->attach($question, ['position' => $i + 1, 'points' => 1]);
        }
        app(QuestionSnapshotService::class)->snapshotAssessment($assessment);

        return [$student, $assessment];
    }
}

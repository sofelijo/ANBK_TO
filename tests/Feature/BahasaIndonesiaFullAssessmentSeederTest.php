<?php

namespace Tests\Feature;

use App\Enums\AiGenerationType;
use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Competency;
use App\Models\User;
use Database\Seeders\BahasaIndonesiaFullAssessmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BahasaIndonesiaFullAssessmentSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_drama_migration_keeps_existing_bundle_and_updates_manual_selector(): void
    {
        $this->seed();
        $this->seed(BahasaIndonesiaFullAssessmentSeeder::class);

        $drama = Competency::where('code', 'BIND-FIKSI-DRAMA')->firstOrFail();
        $questions = $drama->questions()->orderBy('id')->get();
        $this->assertCount(3, $questions);
        $generation = AiGeneration::findOrFail($questions->first()->story_generation_id);
        $legacyPayload = array_merge($generation->request_payload, [
            'competency_id' => $drama->id,
            'competency_code' => 'BIND-INFO-PIDATO',
            'competency_name' => 'Informasi – Drama',
        ]);
        $generation->update(['request_payload' => $legacyPayload]);
        $drama->update(['code' => 'BIND-INFO-PIDATO', 'domain' => 'Informasi', 'name' => 'Informasi – Drama']);

        $migration = require database_path('migrations/2026_11_24_000100_reclassify_bahasa_indonesia_drama_competency.php');
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('competencies', [
            'id' => $drama->id,
            'code' => 'BIND-FIKSI-DRAMA',
            'domain' => 'Fiksi',
            'name' => 'Fiksi – Drama',
        ]);
        $this->assertSame($questions->modelKeys(), $drama->questions()->orderBy('id')->pluck('id')->all());
        $this->assertSame(array_merge($legacyPayload, [
            'competency_code' => 'BIND-FIKSI-DRAMA',
            'competency_name' => 'Fiksi – Drama',
        ]), $generation->fresh()->request_payload);

        $this->actingAs(User::findOrFail($generation->requested_by))
            ->get(route('manual-story-bundles.create', ['subject_id' => $drama->subject_id]))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Questions/ManualBundleCreate')
                ->where('competencies', fn ($items) => collect($items)->firstWhere('id', $drama->id)['name'] === 'Fiksi – Drama'));
    }

    public function test_indonesian_root_competencies_can_be_selected_and_have_question_coverage(): void
    {
        $this->seed();
        $this->seed(BahasaIndonesiaFullAssessmentSeeder::class);

        $source = Assessment::where('title', 'Try Out Bahasa Indonesia Kelas 6 – Paket Lengkap')->firstOrFail();
        $viewer = User::findOrFail($source->created_by);
        $competencies = Competency::where('subject_id', $source->subject_id)
            ->whereNull('parent_id')->orderBy('code')->get();
        $this->assertCount(10, $competencies);
        $slots = $competencies->pluck('id')->all();

        $this->actingAs($viewer)->get(route('assessments.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Assessments/Create')
                ->where('competencies', function ($items) use ($slots): bool {
                    $roots = collect($items)->whereIn('id', $slots);

                    return $roots->count() === 10 && $roots
                        ->every(fn ($item) => $item['parent_id'] === null && filled($item['domain']));
                }));

        $this->actingAs($viewer)->post(route('assessments.store'), [
            'subject_id' => $source->subject_id,
            'competency_slots' => $slots,
            'title' => 'Paket Cakupan Bahasa Indonesia',
            'grade_level' => 6,
            'duration_minutes' => 60,
            'assessment_type' => 'regular',
            'selection_mode' => 'manual',
            'question_ids' => $source->questions->pluck('id')->all(),
            'question_count' => 30,
            'shuffle_questions' => true,
            'shuffle_options' => true,
            'show_navigation' => true,
            'require_all_answers' => true,
        ])->assertSessionHasNoErrors()->assertRedirect(route('assessments.index'));

        $assessment = Assessment::where('title', 'Paket Cakupan Bahasa Indonesia')->firstOrFail();
        $this->assertSame($slots, $assessment->competency_slots);
        $coverage = $assessment->questions->countBy('competency_id')->all();
        $this->assertCount(10, $coverage);

        $this->actingAs($viewer)->get(route('assessments.edit', $assessment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('assessment.competency_slots', $slots)
                ->where('assessment.competency_coverage', fn ($items) => collect($items)->all() === $coverage));

        $this->actingAs($viewer)->get(route('assessments.show', $assessment))
            ->assertInertia(fn (Assert $page) => $page
                ->has('subCompetencies', 10)
                ->where('subCompetencies', fn ($items) => collect($items)
                    ->every(fn ($item) => $item['is_selected_slot'] && $item['question_count'] === 3)));

        $this->actingAs($viewer)->get(route('assessments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('subCompetencies', fn ($items) => collect($items)->whereIn('id', $slots)->count() === 10)
                ->where('assessments', fn ($items) => collect($items)
                    ->firstWhere('id', $assessment->id)['competency_coverage'] == $coverage));
    }

    public function test_it_creates_a_complete_indonesian_assessment_without_duplicates(): void
    {
        $this->seed();
        $this->seed(BahasaIndonesiaFullAssessmentSeeder::class);

        $assessment = Assessment::query()
            ->where('title', 'Try Out Bahasa Indonesia Kelas 6 – Paket Lengkap')
            ->with('questions')
            ->firstOrFail();

        $this->assertSame(75, $assessment->duration_minutes);
        $this->assertSame(AssessmentStatus::Published, $assessment->status);
        $this->assertCount(30, $assessment->questions);
        $this->assertCount(10, $assessment->questions->pluck('stimulus')->unique());
        $this->assertCount(10, $assessment->questions->pluck('competency_id')->unique());
        $this->assertTrue($assessment->questions->every(fn ($question) => $question->status === QuestionStatus::Published));
        $this->assertSame([
            QuestionType::CategoryMatrix->value => 10,
            QuestionType::MultipleChoice->value => 10,
            QuestionType::SingleChoice->value => 10,
        ], $assessment->questions->countBy(fn ($question) => $question->type->value)->sortKeys()->all());
        $this->assertTrue($assessment->questions
            ->groupBy('competency_id')
            ->every(fn ($questions) => $questions->count() === 3));
        $this->assertCount(10, $assessment->questions->pluck('story_generation_id')->unique());
        $this->assertTrue($assessment->questions->every(fn ($question) => $question->story_generation_id !== null));
        $this->assertSame(10, AiGeneration::query()
            ->where('provider', 'seeder')
            ->where('type', AiGenerationType::StoryQuestions)
            ->count());

        $viewer = User::findOrFail($assessment->created_by);
        $generationId = $assessment->questions->first()->story_generation_id;

        $this->actingAs($viewer)
            ->get(route('questions.index', [
                'subject_id' => $assessment->subject_id,
                'search' => 'Jalur Mangrove Teluk Hijau',
            ]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('questions.data', 1)
                ->where('questions.data.0.story_generation_id', $generationId)
                ->where('questions.data.0.bundle_question_count', 3));

        $this->actingAs($viewer)
            ->get(route('story-questions.show', $generationId))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Questions/StoryShow')
                ->has('questions', 3));

        $targetAssessment = Assessment::create([
            'school_id' => $assessment->school_id,
            'subject_id' => $assessment->subject_id,
            'created_by' => $viewer->id,
            'title' => 'Paket Tujuan Bundel',
            'grade_level' => 6,
            'duration_minutes' => 60,
            'status' => AssessmentStatus::Draft,
            'settings' => [],
            'competency_slots' => [],
        ]);

        $this->actingAs($viewer)
            ->get(route('assessments.show', $targetAssessment))
            ->assertInertia(fn (Assert $page) => $page
                ->where('availableBankQuestions', function ($questions) use ($generationId): bool {
                    $bundleItems = collect($questions)->where('story_generation_id', $generationId);

                    return $bundleItems->count() === 3
                        && collect($bundleItems->first()['bundle_questions'])->count() === 3;
                }));

        $this->actingAs($viewer)
            ->post(route('assessments.questions.attach', $targetAssessment), [
                'story_generation_id' => $generationId,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            $assessment->questions->where('story_generation_id', $generationId)->pluck('id')->sort()->values()->all(),
            $targetAssessment->questions()->pluck('questions.id')->sort()->values()->all(),
        );

        $this->assertSame(1, Assessment::query()
            ->where('title', 'Try Out Bahasa Indonesia Kelas 6 – Paket Lengkap')
            ->count());
    }
}

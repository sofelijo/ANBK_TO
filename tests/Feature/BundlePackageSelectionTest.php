<?php

namespace Tests\Feature;

use App\Enums\AssessmentStatus;
use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\BahasaIndonesiaFullAssessmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BundlePackageSelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_bundle_lists_compatible_packages_and_attaches_all_questions_without_duplicates(): void
    {
        [$teacher, $source, $questions, $generationId] = $this->scenario();
        $target = $this->package($teacher, $source->subject_id);
        $mixed = $this->package($teacher, null);
        $wrongSubject = $this->package($teacher, Subject::where('id', '!=', $source->subject_id)->firstOrFail()->id);
        $wrongGrade = $this->package($teacher, $source->subject_id);
        $wrongGrade->update(['grade_level' => 9]);
        $private = $this->package($teacher, $source->subject_id);
        $privateQuestion = $questions->first()->replicate();
        $privateQuestion->status = 'draft';
        $privateQuestion->story_generation_id = null;
        $privateQuestion->save();
        $private->questions()->attach($privateQuestion->id, ['position' => 1, 'points' => 1]);
        // A partially attached bundle remains selectable so its missing questions can be added.
        $target->questions()->attach($questions->first()->id, ['position' => 1, 'points' => 1]);

        $this->actingAs($teacher)->get(route('story-questions.show', $generationId))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Questions/StoryShow')
                ->where('canAddToPackage', true)
                ->where('availablePackages', function ($items) use ($target, $mixed, $wrongSubject, $wrongGrade, $private, $source): bool {
                    $ids = collect($items)->pluck('id');

                    return $ids->contains($target->id) && $ids->contains($mixed->id)
                        && $ids->intersect([$wrongSubject->id, $wrongGrade->id, $private->id, $source->id])->isEmpty();
                })
                ->where('packageUsage', fn ($items) => collect($items)->firstWhere('id', $target->id)['bundleQuestionsCount'] === 1));

        for ($index = 0; $index < 2; $index++) {
            $this->actingAs($teacher)->from(route('story-questions.show', $generationId))
                ->post(route('assessments.questions.attach', $target), ['story_generation_id' => $generationId])
                ->assertSessionHasNoErrors()->assertRedirect(route('story-questions.show', $generationId));
        }
        $this->assertSame($questions->pluck('id')->sort()->values()->all(), $target->questions()->pluck('questions.id')->sort()->values()->all());

        $this->actingAs($teacher)->get(route('story-questions.show', $generationId))
            ->assertInertia(fn (Assert $page) => $page
                ->where('availablePackages', fn ($items) => ! collect($items)->pluck('id')->contains($target->id))
                ->where('packageUsage', fn ($items) => collect($items)->firstWhere('id', $target->id)['bundleQuestionsCount'] === 3));
    }

    public function test_teacher_cannot_attach_a_bundle_until_every_question_is_published(): void
    {
        [$teacher, $source, $questions, $generationId] = $this->scenario();
        $questions->first()->update(['status' => 'review']);
        $target = $this->package($teacher, $source->subject_id);

        $this->actingAs($teacher)->get(route('story-questions.show', $generationId))
            ->assertInertia(fn (Assert $page) => $page->where('canAddToPackage', false)->has('availablePackages', 0));
        $this->actingAs($teacher)->post(route('assessments.questions.attach', $target), ['story_generation_id' => $generationId])
            ->assertUnprocessable();
        $this->assertSame(0, $target->questions()->count());
    }

    private function scenario(): array
    {
        $this->seed();
        $this->seed(BahasaIndonesiaFullAssessmentSeeder::class);
        $source = Assessment::where('title', 'Try Out Bahasa Indonesia Kelas 6 – Paket Lengkap')->firstOrFail();
        $author = User::findOrFail($source->created_by);
        $teacher = User::factory()->create([
            'school_id' => $author->school_id,
            'role' => UserRole::Teacher,
            'is_active' => true,
            'approved_at' => now(),
        ]);
        $generationId = $source->questions()->firstOrFail()->story_generation_id;
        $questions = $source->questions()->where('story_generation_id', $generationId)->get();

        return [$teacher, $source, $questions, $generationId];
    }

    private function package(User $teacher, ?int $subjectId): Assessment
    {
        return Assessment::create([
            'created_by' => $teacher->id,
            'subject_id' => $subjectId,
            'title' => 'Paket Tujuan TOA',
            'grade_level' => 6,
            'duration_minutes' => 60,
            'status' => AssessmentStatus::Draft,
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuestionFormConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $type, array $metadata = []): array
    {
        $school = School::create(['name' => 'Sekolah Audit TOA', 'npsn' => '10999111']);
        $user = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Teacher]);
        $subject = Subject::create(['school_id' => $school->id, 'code' => 'MATH', 'name' => 'Matematika']);
        $competency = Competency::create(['school_id' => $school->id, 'subject_id' => $subject->id, 'code' => 'AUDIT', 'domain' => 'Numerasi', 'name' => 'Kompetensi Audit', 'grade_level' => 6]);
        $question = Question::create(['school_id' => $school->id, 'author_id' => $user->id, 'competency_id' => $competency->id, 'type' => $type, 'status' => 'draft', 'title' => 'Audit TOA', 'prompt' => 'Pilih jawaban benar', 'difficulty' => 1, 'grade_level' => 6, 'metadata' => $metadata]);
        $generation = AiGeneration::create(['school_id' => $school->id, 'requested_by' => $user->id, 'type' => 'story_questions', 'status' => 'completed', 'provider' => 'mock', 'model' => 'mock', 'input_hash' => hash('sha256', 'audit'), 'request_payload' => [], 'result_payload' => ['question_ids' => [$question->id]]]);
        $question->update(['story_generation_id' => $generation->id]);

        return [$user, $question, $generation];
    }

    public function test_inline_matrix_accepts_column_ids_and_preserves_row_images(): void
    {
        $columns = [['id' => (string) Str::uuid(), 'label' => 'Benar'], ['id' => (string) Str::uuid(), 'label' => 'Salah']];
        $rows = [['id' => (string) Str::uuid(), 'statement' => 'Pernyataan satu', 'correct_column_id' => $columns[0]['id'], 'illustration' => ['disk' => 'public', 'path' => 'matrix.png', 'alt' => 'Gambar pernyataan']], ['id' => (string) Str::uuid(), 'statement' => 'Pernyataan dua', 'correct_column_id' => $columns[1]['id']]];
        [$user, $question, $generation] = $this->fixture('category_matrix', ['matrix_columns' => $columns, 'matrix_rows' => $rows]);
        $this->actingAs($user)->put(route('generated-questions.inline-update', [$generation, $question]), ['prompt' => $question->prompt, 'difficulty' => 1, 'matrix_columns' => $columns, 'matrix_rows' => $rows])->assertSessionHasNoErrors();
        $this->assertSame($columns[0]['id'], data_get($question->fresh()->metadata, 'matrix_rows.0.correct_column_id'));
        $this->assertSame('matrix.png', data_get($question->fresh()->metadata, 'matrix_rows.0.illustration.path'));
        $rows[0]['correct_column_id'] = 'invalid-column';
        $this->put(route('generated-questions.inline-update', [$generation, $question]), ['prompt' => $question->prompt, 'difficulty' => 1, 'matrix_columns' => $columns, 'matrix_rows' => $rows])->assertSessionHasErrors('matrix_rows.0.correct_column_index');
    }

    public function test_inline_save_preserves_existing_visuals_and_text_style(): void
    {
        [$user, $question, $generation] = $this->fixture('multiple_choice', ['stimulus_visual' => ['type' => 'table', 'headers' => ['A', 'B'], 'rows' => [['1', '2']]], 'stimulus_visuals' => [['type' => 'table', 'headers' => ['A', 'B'], 'rows' => [['1', '2']]]], 'stimulus_text_style' => ['font_family' => 'serif', 'font_size' => 'lg', 'text_align' => 'justify', 'line_spacing' => 'loose']]);
        $this->actingAs($user)->put(route('generated-questions.inline-update', [$generation, $question]), ['prompt' => $question->prompt, 'difficulty' => 1, 'options' => [['content' => 'Satu', 'is_correct' => true], ['content' => 'Dua', 'is_correct' => true]]])->assertSessionHasNoErrors();
        $this->assertSame('table', data_get($question->fresh()->metadata, 'stimulus_visual.type'));
        $this->assertCount(1, data_get($question->fresh()->metadata, 'stimulus_visuals'));
        $this->assertSame('serif', data_get($question->fresh()->metadata, 'stimulus_text_style.font_family'));
    }

    public function test_removed_option_image_is_not_reused_on_new_option(): void
    {
        [$user, $question, $generation] = $this->fixture('multiple_choice', ['option_illustrations' => [null, null, ['path' => 'old-option.png', 'disk' => 'public', 'alt' => 'Gambar lama']]]);
        $question->options()->createMany([['label' => 'A', 'content' => 'Satu', 'is_correct' => true, 'position' => 1], ['label' => 'B', 'content' => 'Dua', 'is_correct' => true, 'position' => 2], ['label' => 'C', 'content' => 'Lama', 'is_correct' => false, 'position' => 3]]);
        $payload = ['prompt' => $question->prompt, 'difficulty' => 1, 'options' => [['content' => 'Satu', 'is_correct' => true], ['content' => 'Dua', 'is_correct' => true]]];
        $this->actingAs($user)->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasNoErrors();
        $this->assertCount(2, $question->fresh()->options);
        $this->assertNull(data_get($question->fresh()->metadata, 'option_illustrations.2.path'));
        $payload['options'][] = ['id' => null, 'content' => 'Opsi baru', 'is_correct' => false];
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasNoErrors();
        $this->assertNull(data_get($question->fresh()->metadata, 'option_illustrations.2.path'));
        $payload['options'][2]['content'] = '';
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasErrors('options.2.content');
    }

    public function test_mcma_requires_two_correct_answers_in_create_update_and_inline_forms(): void
    {
        [$user, $question, $generation] = $this->fixture('multiple_choice');
        $payload = ['subject_id' => $question->competency->subject_id, 'competency_id' => $question->competency_id, 'type' => 'multiple_choice', 'prompt' => 'Pilih semua jawaban benar', 'explanation' => 'Kedua pilihan benar.', 'difficulty' => 1, 'grade_level' => 6, 'options' => [['content' => 'Satu', 'is_correct' => true], ['content' => 'Dua', 'is_correct' => false]]];
        $this->actingAs($user)->post(route('questions.store'), $payload)->assertSessionHasErrors('options');
        $this->post(route('story-questions.questions.store', $generation), $payload)->assertSessionHasErrors('options');
        $this->put(route('questions.update', $question), $payload)->assertSessionHasErrors('options');
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasErrors('options');
        $payload['options'][1]['is_correct'] = true;
        $this->post(route('questions.store'), $payload)->assertSessionHasNoErrors();
        $this->put(route('questions.update', $question), $payload)->assertSessionHasNoErrors();
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasNoErrors();
    }

    public function test_option_images_follow_saved_option_ids_and_new_options_do_not_inherit_images(): void
    {
        [$user, $question, $generation] = $this->fixture('multiple_choice', ['option_illustrations' => [null, null, ['disk' => 'public', 'path' => 'saved.png']]]);
        $question->options()->createMany([['label' => 'A', 'content' => 'Satu', 'is_correct' => true, 'position' => 1], ['label' => 'B', 'content' => 'Dua', 'is_correct' => true, 'position' => 2], ['label' => 'C', 'content' => '', 'is_correct' => false, 'position' => 3]]);
        $options = $question->options->map->only(['id', 'content', 'is_correct'])->all();
        $payload = ['prompt' => $question->prompt, 'difficulty' => 1, 'options' => $options];
        $this->actingAs($user)->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasNoErrors();
        $this->assertSame('saved.png', data_get($question->fresh()->metadata, 'option_illustrations.2.path'));
        $options = $question->fresh()->options->map->only(['id', 'content', 'is_correct'])->all();
        $options[2] = ['id' => null, 'content' => '', 'is_correct' => false];
        $payload['options'] = $options;
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasErrors('options.2.content');
        $payload['options'][2]['content'] = 'Opsi baru';
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasNoErrors();
        $this->assertNull(data_get($question->fresh()->metadata, 'option_illustrations.2.path'));
    }

    public function test_full_editor_preserves_images_with_string_ids_and_does_not_attach_them_to_replacements(): void
    {
        [$user, $question] = $this->fixture('multiple_choice', ['option_illustrations' => [null, null, ['disk' => 'public', 'path' => 'full-editor.png']]]);
        $question->options()->createMany([['label' => 'A', 'content' => 'Satu', 'is_correct' => true, 'position' => 1], ['label' => 'B', 'content' => 'Dua', 'is_correct' => true, 'position' => 2], ['label' => 'C', 'content' => '', 'is_correct' => false, 'position' => 3]]);
        $options = $question->options->map(fn ($option) => ['id' => (string) $option->id, 'content' => $option->content, 'is_correct' => $option->is_correct])->all();
        $payload = ['subject_id' => $question->competency->subject_id, 'competency_id' => $question->competency_id, 'type' => 'multiple_choice', 'prompt' => $question->prompt, 'difficulty' => 1, 'grade_level' => 6, 'options' => $options];
        $this->actingAs($user)->put(route('questions.update', $question), $payload)->assertSessionHasNoErrors();
        $this->assertSame('full-editor.png', data_get($question->fresh()->metadata, 'option_illustrations.2.path'));
        $payload['options'] = $question->fresh()->options->map(fn ($option) => ['id' => (string) $option->id, 'content' => $option->content, 'is_correct' => $option->is_correct])->all();
        $payload['options'][2] = ['id' => null, 'content' => 'Opsi pengganti', 'is_correct' => false];
        $this->put(route('questions.update', $question), $payload)->assertSessionHasNoErrors();
        $this->assertNull(data_get($question->fresh()->metadata, 'option_illustrations.2.path'));
    }

    public function test_zero_answer_is_preserved_in_create_update_inline_and_bundle_add_forms(): void
    {
        [$user, $question, $generation] = $this->fixture('short_answer');
        $payload = ['subject_id' => $question->competency->subject_id, 'competency_id' => $question->competency_id, 'type' => 'short_answer', 'prompt' => 'Berapa hasil 1 dikurangi 1?', 'explanation' => 'Hasilnya nol.', 'difficulty' => 1, 'grade_level' => 6, 'accepted_answers' => ['0']];
        $this->actingAs($user)->post(route('questions.store'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(['0'], Question::latest('id')->first()->metadata['accepted_answers']);
        $this->put(route('questions.update', $question), $payload)->assertSessionHasNoErrors();
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasNoErrors();
        $this->assertSame(['0'], $question->fresh()->metadata['accepted_answers']);
        $this->post(route('story-questions.questions.store', $generation), $payload)->assertSessionHasNoErrors();
        $this->assertSame(['0'], Question::latest('id')->first()->metadata['accepted_answers']);
    }

    public function test_bundle_statement_count_is_enforced_in_full_and_inline_editors(): void
    {
        $columns = [['id' => (string) Str::uuid(), 'label' => 'Benar'], ['id' => (string) Str::uuid(), 'label' => 'Salah']];
        $rows = collect(range(1, 3))->map(fn ($i) => ['id' => (string) Str::uuid(), 'statement' => 'Pernyataan '.$i, 'correct_column_id' => $columns[0]['id']])->all();
        [$user, $question, $generation] = $this->fixture('category_matrix', ['bundle_answer_format' => 'true_false', 'matrix_columns' => $columns, 'matrix_rows' => $rows]);
        $payload = ['subject_id' => $question->competency->subject_id, 'competency_id' => $question->competency_id, 'type' => 'category_matrix', 'grade_level' => 6, 'prompt' => $question->prompt, 'difficulty' => 1, 'matrix_columns' => $columns, 'matrix_rows' => array_map(fn ($row) => [...$row, 'correct_column_index' => 0], array_slice($rows, 0, 2))];
        $this->actingAs($user)->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasErrors('matrix_rows');
        $this->put(route('questions.update', $question), $payload)->assertSessionHasErrors('matrix_rows');
        $this->assertCount(3, $question->fresh()->metadata['matrix_rows']);
        $payload['matrix_rows'] = array_map(fn ($row) => [...$row, 'correct_column_index' => 0], $rows);
        $this->put(route('generated-questions.inline-update', [$generation, $question]), $payload)->assertSessionHasNoErrors();
        $this->put(route('questions.update', $question), $payload)->assertSessionHasNoErrors();
    }

    public function test_added_manual_bundle_question_inherits_shared_stimulus_image_and_layout(): void
    {
        [$user, $question, $generation] = $this->fixture('single_choice', ['illustration' => ['disk' => 'public', 'path' => 'shared-stimulus.png', 'document_x' => 15, 'document_y' => 30, 'display_width' => 400], 'stimulus_text_style' => ['font_family' => 'serif'], 'additional_illustrations' => [['disk' => 'public', 'path' => 'extra.png']]]);
        $question->update(['stimulus' => 'Cerita bersama.']);
        $generation->update(['request_payload' => ['source' => 'manual', 'format' => 'story'], 'result_payload' => ['story' => 'Cerita bersama.', 'title' => 'Bundle TOA', 'question_ids' => [$question->id]]]);
        $this->actingAs($user)->post(route('story-questions.questions.store', $generation), ['competency_id' => $question->competency_id, 'type' => 'single_choice', 'prompt' => 'Pilih satu jawaban.', 'explanation' => 'Pilihan pertama benar.', 'difficulty' => 1, 'options' => [['content' => 'Satu', 'is_correct' => true], ['content' => 'Dua', 'is_correct' => false]]])->assertSessionHasNoErrors();
        $added = Question::latest('id')->first();
        $this->assertSame('Cerita bersama.', $added->stimulus);
        $this->assertSame($question->illustration_url, $added->illustration_url);
        $this->assertSame($question->metadata['illustration'], $added->metadata['illustration']);
        $this->assertSame($question->metadata['stimulus_text_style'], $added->metadata['stimulus_text_style']);
        $this->assertSame($question->additional_illustration_urls, $added->additional_illustration_urls);
        $this->assertNotNull($question->illustration_url);
    }
}

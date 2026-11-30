<?php

namespace App\Services;

use App\Enums\QuestionType;
use App\Models\Question;
use App\Support\StorageUrl;

class StudentQuestionPresenter
{
    public function __construct(private QuestionSnapshotService $snapshots) {}

    public function present(Question $question, int $questionIndex = 0, string $shuffleKey = '', bool $shuffleOptions = false, ?array $response = null): array
    {
        $snapshot = $this->snapshots->forQuestion($question);
        $type = QuestionType::from($snapshot['type']);
        $metadata = $snapshot['metadata'] ?? [];
        $isIndonesian = $question->competency?->subject?->code === 'BIND';
        $numberedOptions = $isIndonesian && $type === QuestionType::MultipleChoice;
        $options = collect($snapshot['options'] ?? []);
        if ($shuffleOptions) {
            $options = $options->sortBy(
                fn (array $option): string => hash('sha256', "{$shuffleKey}:question:{$question->id}:option:{$option['id']}"),
            )->values();
        }

        $matching = null;
        if ($type === QuestionType::Matching) {
            $pairs = collect($metadata['matching_pairs'] ?? []);
            $rightItems = $pairs->map(fn (array $pair): array => [
                'id' => $pair['right_id'],
                'content' => $pair['right'],
            ])->merge(collect($metadata['matching_distractors'] ?? [])->map(fn (array $distractor): array => [
                'id' => $distractor['id'],
                'content' => $distractor['content'],
            ]));

            if ($shuffleOptions) {
                $rightItems = $rightItems->sortBy(
                    fn (array $item): string => hash('sha256', "{$shuffleKey}:question:{$question->id}:match:{$item['id']}"),
                );
            }

            $matching = [
                'left_items' => $pairs->map(fn (array $pair): array => [
                    'id' => $pair['left_id'],
                    'content' => $pair['left'],
                ])->values(),
                'right_items' => $rightItems->values(),
            ];
        }

        $matrix = null;
        if ($type === QuestionType::CategoryMatrix) {
            $columns = collect($metadata['matrix_columns'] ?? []);
            if ($shuffleOptions) {
                $columns = $columns->sortBy(
                    fn (array $column): string => hash('sha256', "{$shuffleKey}:question:{$question->id}:matrix:{$column['id']}"),
                );
            }

            $matrix = [
                'columns' => $columns->map(fn (array $column): array => [
                    'id' => $column['id'],
                    'label' => $column['label'],
                ])->values(),
                'rows' => collect($metadata['matrix_rows'] ?? [])->values()->map(fn (array $row, int $rowIndex): array => [
                    'id' => $row['id'],
                    'label' => $isIndonesian ? (string) ($rowIndex + 1) : chr(65 + $rowIndex),
                    'statement' => $row['statement'],
                    'image_url' => $this->storedImageUrl(data_get($row, 'illustration')),
                    'image_alt' => data_get($row, 'illustration.alt'),
                ]),
            ];
        }

        return [
            'id' => $question->id,
            'type' => $type->value,
            'stimulus' => $snapshot['stimulus'],
            'stimulus_text_style' => $metadata['stimulus_text_style'] ?? null,
            'stimulus_visual' => $metadata['stimulus_visual'] ?? null,
            'stimulus_visuals' => $metadata['stimulus_visuals'] ?? null,
            'illustration_url' => $this->snapshots->illustrationUrl($snapshot),
            'secondary_illustration_url' => $this->snapshots->secondaryIllustrationUrl($snapshot),
            'additional_illustration_urls' => $this->snapshots->additionalIllustrationUrls($snapshot),
            'illustration_display' => [
                'source' => data_get($metadata, 'illustration.source'),
                'width' => (int) data_get($metadata, 'illustration.display_width', 800),
                'height' => (int) data_get($metadata, 'illustration.display_height', 450),
                'text_position' => (int) data_get($metadata, 'illustration.text_position', 0),
                'document_x' => (float) data_get($metadata, 'illustration.document_x', 8),
                'document_y' => (float) data_get($metadata, 'illustration.document_y', 18),
                'zoom' => (float) data_get($metadata, 'illustration.display_zoom', 1),
                'offset_x' => (float) data_get($metadata, 'illustration.display_offset_x', 0),
                'offset_y' => (float) data_get($metadata, 'illustration.display_offset_y', 0),
            ],
            'secondary_illustration_display' => [
                'width' => (int) data_get($metadata, 'secondary_illustration.display_width', 320),
                'document_x' => (float) data_get($metadata, 'secondary_illustration.document_x', 48),
                'document_y' => (float) data_get($metadata, 'secondary_illustration.document_y', 48),
                'alt' => data_get($metadata, 'secondary_illustration.alt', 'Gambar stimulus kedua'),
            ],
            'additional_illustration_displays' => collect(data_get($metadata, 'additional_illustrations', []))->map(fn (array $illustration): array => [
                'width' => (int) ($illustration['display_width'] ?? 320),
                'document_x' => (float) ($illustration['document_x'] ?? 20),
                'document_y' => (float) ($illustration['document_y'] ?? 20),
                'alt' => $illustration['alt'] ?? 'Gambar stimulus tambahan',
            ])->values(),
            'prompt' => $snapshot['prompt'],
            'position' => $questionIndex + 1,
            'numbered_options' => $numberedOptions,
            'matching' => $matching,
            'matrix' => $matrix,
            'options' => $options->values()->map(fn (array $option, int $optionIndex): array => [
                'id' => $option['id'],
                'label' => $numberedOptions ? (string) ($optionIndex + 1) : chr(65 + $optionIndex),
                'content' => $option['content'],
                'image_url' => $this->storedImageUrl(data_get($metadata, 'option_illustrations.'.((int) ($option['position'] ?? 0) - 1))),
                'image_alt' => data_get($metadata, 'option_illustrations.'.((int) ($option['position'] ?? 0) - 1).'.alt'),
            ]),
            'response' => $response,
        ];
    }

    private function storedImageUrl(mixed $illustration): ?string
    {
        $disk = data_get($illustration, 'disk');
        $path = data_get($illustration, 'path');

        return is_string($disk) && $disk !== '' && is_string($path) && $path !== ''
            ? StorageUrl::for($disk, $path)
            : null;
    }
}

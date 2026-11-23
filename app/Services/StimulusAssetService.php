<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class StimulusAssetService
{
    public function __construct(private StimulusImageService $imageService) {}

    public function rules(): array
    {
        return [
            'math_stimulus' => ['nullable', 'boolean'],
            'stimulus_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'stimulus_image_alt' => ['nullable', 'string', 'max:255'],
            'stimulus_images_updated' => ['nullable', 'boolean'],
            'stimulus_images' => ['nullable', 'array', 'max:20'],
            'stimulus_images.*.file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'stimulus_images.*.retained_index' => ['nullable', 'integer', 'between:0,19', 'distinct'],
            'stimulus_images.*.alt' => ['nullable', 'string', 'max:255'],
            'stimulus_images.*.x' => ['required_with:stimulus_images', 'numeric', 'between:0,100'],
            'stimulus_images.*.y' => ['required_with:stimulus_images', 'numeric', 'between:0,100'],
            'stimulus_images.*.width' => ['required_with:stimulus_images', 'numeric', 'between:100,800'],
            'stimulus_text_style' => ['nullable', 'array'],
            'stimulus_text_style.font_family' => ['nullable', Rule::in(['sans', 'serif', 'mono'])],
            'stimulus_text_style.font_size' => ['nullable', Rule::in(['sm', 'base', 'lg', 'xl'])],
            'stimulus_text_style.text_align' => ['nullable', Rule::in(['left', 'center', 'right', 'justify'])],
            'stimulus_text_style.line_spacing' => ['nullable', Rule::in(['normal', 'relaxed', 'loose'])],
        ];
    }

    public function resolve(Request $request, array $data, array $existingMetadata): array
    {
        if ($request->boolean('math_stimulus')) {
            return app(SharedStimulusService::class)->resolve($request, $existingMetadata, $this->imageService);
        }
        $existingIllustrations = $this->illustrations($existingMetadata);
        $illustrations = $existingIllustrations;
        $uploadedIllustrations = [];
        $usesEditor = $request->boolean('stimulus_images_updated') || $request->has('stimulus_images');
        $textStyle = $data['stimulus_text_style'] ?? ($existingMetadata['stimulus_text_style'] ?? []);

        try {
            if ($usesEditor) {
                $illustrations = [];
                foreach ($data['stimulus_images'] ?? [] as $index => $image) {
                    $field = "stimulus_images.{$index}.file";
                    if ($request->hasFile($field)) {
                        $illustration = $this->imageService->store($request->file($field), $request->user()->school_id, $image['alt'] ?? '', $field);
                        $uploadedIllustrations[] = $illustration;
                    } else {
                        $retainedIndex = $image['retained_index'] ?? null;
                        if ($retainedIndex === null || ! isset($existingIllustrations[$retainedIndex])) {
                            throw ValidationException::withMessages([$field => 'Unggah gambar atau pilih gambar dari draft ini.']);
                        }
                        $illustration = $existingIllustrations[$retainedIndex];
                    }
                    $illustrations[] = [
                        ...$illustration,
                        'alt' => trim($image['alt'] ?? '') ?: 'Gambar stimulus',
                        'display_width' => (float) $image['width'],
                        'document_x' => min((float) $image['x'], 100 - min(90, (float) $image['width'] / 768 * 100)),
                        'document_y' => (float) $image['y'],
                    ];
                }
            } elseif ($request->hasFile('stimulus_image')) {
                $illustration = [
                    ...$this->imageService->store($request->file('stimulus_image'), $request->user()->school_id,
                        trim($data['stimulus_image_alt'] ?? '') ?: 'Gambar pendukung stimulus '.($data['title'] ?: 'draft bundle')),
                    'display_width' => 800, 'display_height' => 450,
                    'display_zoom' => 1, 'display_offset_x' => 0, 'display_offset_y' => 0,
                ];
                $uploadedIllustrations[] = $illustration;
                $illustrations = [$illustration];
            }

            return ['illustrations' => $illustrations, 'textStyle' => $textStyle, 'uploaded' => $uploadedIllustrations];
        } catch (Throwable $exception) {
            foreach ($uploadedIllustrations as $image) {
                Storage::disk($image['disk'])->delete($image['path']);
            }
            throw $exception;
        }
    }

    public function illustrations(array $metadata): array
    {
        return array_values(array_filter([
            $metadata['illustration'] ?? null, $metadata['secondary_illustration'] ?? null,
            ...($metadata['additional_illustrations'] ?? []),
        ]));
    }

    public function metadata(array $metadata, array $assets): array
    {
        unset($metadata['illustration'], $metadata['secondary_illustration'], $metadata['additional_illustrations']);
        if (isset($assets['metadata'])) {
            unset($metadata['stimulus_visual'], $metadata['stimulus_visuals']);

            return [...$metadata, ...$assets['metadata']];
        }
        $images = $assets['illustrations'];
        $metadata['stimulus_text_style'] = $assets['textStyle'];
        if (isset($images[0])) {
            $metadata['illustration'] = $images[0];
        }
        if (isset($images[1])) {
            $metadata['secondary_illustration'] = $images[1];
        }
        if (count($images) > 2) {
            $metadata['additional_illustrations'] = array_slice($images, 2);
        }

        return $metadata;
    }
}

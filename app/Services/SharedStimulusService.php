<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class SharedStimulusService
{
    public function __construct(private EducationalGeometryTemplateSvgRenderer $geometryTemplateRenderer) {}

    public function rules(): array
    {
        return [
            'stimulus' => ['nullable', 'string', 'max:20000'],
            'stimulus_font_family' => ['nullable', Rule::in(['sans', 'serif', 'mono'])],
            'stimulus_font_size' => ['nullable', Rule::in(['sm', 'base', 'lg', 'xl'])],
            'stimulus_text_align' => ['nullable', Rule::in(['left', 'center', 'right', 'justify'])],
            'stimulus_line_spacing' => ['nullable', Rule::in(['normal', 'relaxed', 'loose'])],
            'stimulus_visual_type' => ['nullable', Rule::in(['none', 'table', 'bar_chart', 'pictogram', 'pie_chart'])],
            'stimulus_visual_title' => ['exclude_if:stimulus_visual_type,none', 'nullable', 'string', 'max:255'],
            'stimulus_table_headers' => ['exclude_unless:stimulus_visual_type,table', 'required', 'array', 'between:2,6'],
            'stimulus_table_headers.*' => ['required', 'string', 'max:100'],
            'stimulus_table_rows' => ['exclude_unless:stimulus_visual_type,table', 'required', 'array', 'between:1,15'],
            'stimulus_table_rows.*' => ['required', 'array'],
            'stimulus_table_rows.*.*' => ['required', 'string', 'max:500'],
            'stimulus_chart_mode' => ['exclude_unless:stimulus_visual_type,bar_chart', 'nullable', Rule::in(['single', 'grouped'])],
            'stimulus_chart_items' => ['exclude_if:stimulus_chart_mode,grouped', 'exclude_unless:stimulus_visual_type,bar_chart', 'required', 'array', 'between:2,12'],
            'stimulus_chart_items.*.label' => ['exclude_if:stimulus_chart_mode,grouped', 'required', 'string', 'max:60'],
            'stimulus_chart_items.*.value' => ['exclude_if:stimulus_chart_mode,grouped', 'required', 'numeric', 'min:0', 'max:1000000000'],
            'stimulus_chart_series_labels' => ['exclude_unless:stimulus_chart_mode,grouped', 'required', 'array', 'between:2,4'],
            'stimulus_chart_series_labels.*' => ['required', 'string', 'max:60'],
            'stimulus_chart_grouped_categories' => ['exclude_unless:stimulus_chart_mode,grouped', 'required', 'array', 'between:2,8'],
            'stimulus_chart_grouped_categories.*.label' => ['required', 'string', 'max:60'],
            'stimulus_chart_grouped_categories.*.values' => ['required', 'array'],
            'stimulus_chart_grouped_categories.*.values.*' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'stimulus_chart_x_axis_label' => ['exclude_unless:stimulus_visual_type,bar_chart', 'nullable', 'string', 'max:100'],
            'stimulus_chart_y_axis_label' => ['exclude_unless:stimulus_visual_type,bar_chart', 'nullable', 'string', 'max:100'],
            'stimulus_chart_maximum' => ['exclude_unless:stimulus_visual_type,bar_chart', 'nullable', 'numeric', 'gt:0', 'max:1000000000'],
            'stimulus_pictogram_symbol' => ['exclude_unless:stimulus_visual_type,pictogram', 'required', 'string', 'max:20'],
            'stimulus_pictogram_legend_value' => ['exclude_unless:stimulus_visual_type,pictogram', 'required', 'numeric', 'gt:0', 'max:1000000000'],
            'stimulus_pictogram_unit' => ['exclude_unless:stimulus_visual_type,pictogram', 'nullable', 'string', 'max:50'],
            'stimulus_pictogram_items' => ['exclude_unless:stimulus_visual_type,pictogram', 'required', 'array', 'between:2,12'],
            'stimulus_pictogram_items.*.label' => ['required', 'string', 'max:60'],
            'stimulus_pictogram_items.*.value' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'stimulus_pie_unit' => ['exclude_unless:stimulus_visual_type,pie_chart', 'nullable', 'string', 'max:50'],
            'stimulus_pie_total_mode' => ['exclude_unless:stimulus_visual_type,pie_chart', 'nullable', Rule::in(['percentage', 'degrees', 'custom'])],
            'stimulus_pie_total' => ['exclude_unless:stimulus_visual_type,pie_chart', 'nullable', 'numeric', 'gt:0', 'max:1000000000'],
            'stimulus_pie_total_asked' => ['exclude_unless:stimulus_visual_type,pie_chart', 'nullable', 'boolean'],
            'stimulus_pie_items' => ['exclude_unless:stimulus_visual_type,pie_chart', 'required', 'array', 'between:2,12'],
            'stimulus_pie_items.*.label' => ['required', 'string', 'max:60'],
            'stimulus_pie_items.*.value' => ['required', 'numeric', 'min:0', 'max:1000000000'],
            'stimulus_pie_items.*.asked' => ['nullable', 'boolean'],
            'stimulus_pie_items.*.auto_calculate' => ['nullable', 'boolean'],
            'stimulus_visuals_extra' => ['nullable', 'array', 'max:5'],
            'stimulus_visuals_extra.*' => ['required', 'array'],
            'stimulus_visuals_extra.*.type' => ['required', Rule::in(['table', 'bar_chart', 'pictogram', 'pie_chart'])],
            'stimulus_visuals_extra.*.title' => ['nullable', 'string', 'max:255'],
            'stimulus_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'stimulus_image_secondary' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'stimulus_images_additional' => ['nullable', 'array', 'max:18'],
            'stimulus_images_additional.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:max_width=5000,max_height=5000'],
            'stimulus_images_additional_layouts' => ['nullable', 'array', 'max:18'],
            'stimulus_images_additional_layouts.*.source' => ['required', Rule::in(['existing', 'upload'])],
            'stimulus_images_additional_layouts.*.source_index' => ['required', 'integer', 'min:0', 'max:99'],
            'stimulus_images_additional_layouts.*.x' => ['required', 'numeric', 'between:0,90'],
            'stimulus_images_additional_layouts.*.y' => ['required', 'numeric', 'between:0,90'],
            'stimulus_images_additional_layouts.*.width' => ['required', 'integer', 'between:100,1200'],
            'stimulus_images_additional_layouts.*.alt' => ['nullable', 'string', 'max:255'],
            'stimulus_image_source' => ['nullable', Rule::in(['upload', 'template'])],
            'stimulus_svg_template' => ['nullable', Rule::in(EducationalGeometryTemplateSvgRenderer::TEMPLATES)],
            'stimulus_svg_dimension_a' => ['nullable', 'numeric', 'between:-1000000,1000000'],
            'stimulus_svg_dimension_b' => ['nullable', 'numeric', 'between:-1000000,1000000'],
            'stimulus_svg_dimension_c' => ['nullable', 'numeric', 'between:-1000000,1000000'],
            'stimulus_svg_dimension_a_asked' => ['nullable', 'boolean'],
            'stimulus_svg_dimension_b_asked' => ['nullable', 'boolean'],
            'stimulus_svg_dimension_c_asked' => ['nullable', 'boolean'],
            'stimulus_svg_show_area' => ['nullable', 'boolean'],
            'stimulus_svg_area_asked' => ['nullable', 'boolean'],
            'stimulus_svg_show_perimeter' => ['nullable', 'boolean'],
            'stimulus_svg_perimeter_asked' => ['nullable', 'boolean'],
            'stimulus_svg_unit' => ['nullable', 'string', 'max:20'],
            'stimulus_svg_zoom' => ['nullable', 'numeric', 'between:0.25,3'],
            'stimulus_svg_offset_x' => ['nullable', 'numeric', 'between:-500,500'],
            'stimulus_svg_offset_y' => ['nullable', 'numeric', 'between:-300,300'],
            'stimulus_fraction_models' => ['nullable', 'array', 'between:2,4'],
            'stimulus_fraction_models.*.numerator' => ['required_with:stimulus_fraction_models', 'integer', 'between:0,24'],
            'stimulus_fraction_models.*.denominator' => ['required_with:stimulus_fraction_models', 'integer', 'between:1,24'],
            'stimulus_fraction_models.*.shaded_parts' => ['nullable', 'array', 'max:24'],
            'stimulus_fraction_models.*.shaded_parts.*' => ['integer', 'between:0,23'],
            'stimulus_svg_overlays' => ['nullable', 'array', 'max:20'],
            'stimulus_svg_overlays.*.id' => ['required', 'uuid', 'distinct'],
            'stimulus_svg_overlays.*.type' => ['required', Rule::in(['text', 'symbol'])],
            'stimulus_svg_overlays.*.content' => ['required', 'string', 'max:100'],
            'stimulus_svg_overlays.*.x' => ['required', 'numeric', 'between:0,1000'],
            'stimulus_svg_overlays.*.y' => ['required', 'numeric', 'between:0,600'],
            'stimulus_svg_overlays.*.font_size' => ['required', 'numeric', 'between:12,160'],
            'stimulus_svg_overlays.*.color' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'stimulus_svg_overlays.*.rotation' => ['required', 'numeric', 'between:-180,180'],
            'stimulus_protractor_angles' => ['nullable', 'array', 'max:8'],
            'stimulus_protractor_angles.*.id' => ['required', 'uuid', 'distinct'],
            'stimulus_protractor_angles.*.label' => ['required', 'string', 'max:12', 'distinct'],
            'stimulus_protractor_angles.*.degrees' => ['required', 'numeric', 'gt:0', 'max:360'],
            'stimulus_protractor_angles.*.asked' => ['required', 'boolean'],
            'stimulus_templates_extra' => ['nullable', 'array', 'max:5'],
            'stimulus_templates_extra.*.template' => ['required', Rule::in(EducationalGeometryTemplateSvgRenderer::TEMPLATES)],
            'stimulus_templates_extra.*.dimension_a' => ['required', 'numeric', 'between:-1000000,1000000'],
            'stimulus_templates_extra.*.dimension_b' => ['nullable', 'numeric', 'between:-1000000,1000000'],
            'stimulus_templates_extra.*.dimension_c' => ['nullable', 'numeric', 'between:-1000000,1000000'],
            'stimulus_templates_extra.*.dimension_a_asked' => ['nullable', 'boolean'],
            'stimulus_templates_extra.*.dimension_b_asked' => ['nullable', 'boolean'],
            'stimulus_templates_extra.*.dimension_c_asked' => ['nullable', 'boolean'],
            'stimulus_templates_extra.*.show_area' => ['nullable', 'boolean'],
            'stimulus_templates_extra.*.area_asked' => ['nullable', 'boolean'],
            'stimulus_templates_extra.*.show_perimeter' => ['nullable', 'boolean'],
            'stimulus_templates_extra.*.perimeter_asked' => ['nullable', 'boolean'],
            'stimulus_templates_extra.*.unit' => ['nullable', 'string', 'max:20'],
            'stimulus_templates_extra.*.zoom' => ['nullable', 'numeric', 'between:0.25,3'],
            'stimulus_templates_extra.*.offset_x' => ['nullable', 'numeric', 'between:-500,500'],
            'stimulus_templates_extra.*.offset_y' => ['nullable', 'numeric', 'between:-300,300'],
            'stimulus_templates_extra.*.fraction_models' => ['nullable', 'array', 'max:4'],
            'stimulus_templates_extra.*.overlays' => ['nullable', 'array', 'max:20'],
            'stimulus_templates_extra.*.protractor_angles' => ['nullable', 'array', 'max:8'],
            'stimulus_templates_extra.*.alt' => ['nullable', 'string', 'max:255'],
            'stimulus_image_width' => ['nullable', 'integer', 'between:100,1600'],
            'stimulus_image_height' => ['nullable', 'integer', 'between:100,1200'],
            'stimulus_image_position' => ['nullable', 'integer', 'between:0,100'],
            'stimulus_image_document_x' => ['nullable', 'numeric', 'between:0,90'],
            'stimulus_image_document_y' => ['nullable', 'numeric', 'between:0,90'],
            'stimulus_image_secondary_width' => ['nullable', 'integer', 'between:100,1200'],
            'stimulus_image_secondary_x' => ['nullable', 'numeric', 'between:0,90'],
            'stimulus_image_secondary_y' => ['nullable', 'numeric', 'between:0,90'],
            'stimulus_image_secondary_alt' => ['nullable', 'string', 'max:255'],
            'remove_stimulus_image_secondary' => ['nullable', 'boolean'],
            'stimulus_upload_zoom' => ['nullable', 'numeric', 'between:0.25,3'],
            'stimulus_upload_offset_x' => ['nullable', 'numeric', 'between:-100,100'],
            'stimulus_upload_offset_y' => ['nullable', 'numeric', 'between:-100,100'],
            'stimulus_image_alt' => ['nullable', 'string', 'max:255'],
            'remove_stimulus_image' => ['nullable', 'boolean'],
        ];
    }

    public function normalize(array $data): array
    {
        $data['stimulus_visual_type'] ??= 'none';
        if ($data['stimulus_visual_type'] === 'bar_chart') {
            $data['stimulus_chart_mode'] ??= 'single';
        }

        if (($data['stimulus_image_source'] ?? null) === 'template') {
            $template = $data['stimulus_svg_template'] ?? null;
            if (! $template || ! isset($data['stimulus_svg_dimension_a'])) {
                throw ValidationException::withMessages([
                    'stimulus_svg_template' => 'Pilih template dan isi ukuran utamanya.',
                ]);
            }
            $templateConfig = collect($this->stimulusSvgTemplates())->firstWhere('value', $template);
            foreach (['b', 'c'] as $dimension) {
                if (isset($templateConfig["dimension_{$dimension}_label"]) && ! isset($data["stimulus_svg_dimension_{$dimension}"])) {
                    throw ValidationException::withMessages([
                        "stimulus_svg_dimension_{$dimension}" => 'Lengkapi semua nilai yang dibutuhkan template ini.',
                    ]);
                }
            }
            if (! ($templateConfig['allow_signed_dimensions'] ?? false)) {
                foreach (['a', 'b', 'c'] as $dimension) {
                    $key = "stimulus_svg_dimension_{$dimension}";
                    $allowsZeroNumerator = $template === 'fraction_equivalent_circles' && $dimension === 'a' && (float) ($data[$key] ?? 0) === 0.0;
                    if (isset($data[$key]) && (float) $data[$key] <= 0 && ! $allowsZeroNumerator) {
                        throw ValidationException::withMessages([$key => 'Nilai harus lebih besar dari nol.']);
                    }
                }
            }
            if (in_array($template, ['circle_sector', 'shaded_circle_sector'], true) && (float) ($data['stimulus_svg_dimension_b'] ?? 0) > 360) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Sudut pusat maksimal 360 derajat.',
                ]);
            }
            if (in_array($template, ['annulus', 'shaded_annulus'], true) && (float) ($data['stimulus_svg_dimension_b'] ?? 0) >= (float) $data['stimulus_svg_dimension_a']) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Jari-jari dalam harus lebih kecil dari jari-jari luar.',
                ]);
            }
            if ($template === 'composite_square_quarter_circle' && (float) ($data['stimulus_svg_dimension_b'] ?? 0) > (float) $data['stimulus_svg_dimension_a']) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Jari-jari seperempat lingkaran tidak boleh melebihi sisi persegi.',
                ]);
            }
            if ($template === 'shaded_square_circle' && (2 * (float) ($data['stimulus_svg_dimension_b'] ?? 0)) > (float) $data['stimulus_svg_dimension_a']) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Diameter lingkaran tidak boleh melebihi sisi persegi.',
                ]);
            }
            if ($template === 'composite_rectangle_two_quarters' && (float) ($data['stimulus_svg_dimension_b'] ?? 0) > (float) $data['stimulus_svg_dimension_a']) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Lebar tidak boleh melebihi panjang untuk susunan dua seperempat lingkaran ini.',
                ]);
            }
            if ($template === 'composite_l_shape' && (float) ($data['stimulus_svg_dimension_c'] ?? 0) >= min((float) $data['stimulus_svg_dimension_a'], (float) $data['stimulus_svg_dimension_b'])) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_c' => 'Ukuran lekukan harus lebih kecil dari panjang dan tinggi total.',
                ]);
            }
            if ($template === 'shaded_rectangle_circle' && (2 * (float) ($data['stimulus_svg_dimension_c'] ?? 0)) > min((float) $data['stimulus_svg_dimension_a'], (float) $data['stimulus_svg_dimension_b'])) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_c' => 'Diameter lingkaran tidak boleh melebihi sisi terpendek persegi panjang.',
                ]);
            }
            if ($template === 'circle_chord' && (float) ($data['stimulus_svg_dimension_b'] ?? 0) > (2 * (float) $data['stimulus_svg_dimension_a'])) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Panjang tali busur tidak boleh melebihi diameter lingkaran.',
                ]);
            }
            if ($template === 'cone_net' && (float) ($data['stimulus_svg_dimension_b'] ?? 0) < (float) $data['stimulus_svg_dimension_a']) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Garis pelukis kerucut tidak boleh lebih pendek dari jari-jari alas.',
                ]);
            }
            if ($template === 'fraction_equivalent_circles') {
                $fractionModels = $data['stimulus_fraction_models'] ?? [];
                if (count($fractionModels) < 2 || count($fractionModels) > 4) {
                    throw ValidationException::withMessages([
                        'stimulus_fraction_models' => 'Pilih 2–4 lingkaran pecahan.',
                    ]);
                }
                foreach ($fractionModels as $index => $model) {
                    if ((int) $model['numerator'] > (int) $model['denominator']) {
                        throw ValidationException::withMessages([
                            "stimulus_fraction_models.{$index}.numerator" => 'Bagian yang diarsir tidak boleh melebihi total bagian.',
                        ]);
                    }
                    $shadedParts = array_values(array_unique($model['shaded_parts'] ?? []));
                    if (count($shadedParts) !== (int) $model['numerator'] || collect($shadedParts)->contains(fn ($part): bool => (int) $part >= (int) $model['denominator'])) {
                        throw ValidationException::withMessages([
                            "stimulus_fraction_models.{$index}.shaded_parts" => 'Pilihan sektor arsiran tidak sesuai dengan jumlah bagian lingkaran.',
                        ]);
                    }
                }
            } elseif (str_starts_with((string) $template, 'fraction_')) {
                $numerator = (float) $data['stimulus_svg_dimension_a'];
                $denominator = (float) $data['stimulus_svg_dimension_b'];
                $factor = (float) ($data['stimulus_svg_dimension_c'] ?? 2);
                if (floor($numerator) !== $numerator || floor($denominator) !== $denominator || $numerator > $denominator || $denominator > 24) {
                    throw ValidationException::withMessages([
                        'stimulus_svg_dimension_a' => 'Pembilang dan penyebut harus bilangan bulat, pembilang tidak melebihi penyebut, dan penyebut maksimal 24.',
                    ]);
                }
                if (str_starts_with((string) $template, 'fraction_equivalent_') && (floor($factor) !== $factor || $factor < 2 || $factor > 4 || ($denominator * $factor) > 24)) {
                    throw ValidationException::withMessages([
                        'stimulus_svg_dimension_c' => 'Faktor harus bilangan bulat 2–4 dan hasil penyebut maksimal 24 bagian.',
                    ]);
                }
            }
            $angle = (float) ($data['stimulus_svg_dimension_a'] ?? 0);
            $invalidAngle = match ($template) {
                'angle_acute' => $angle >= 90,
                'angle_right' => $angle !== 90.0,
                'angle_obtuse' => $angle <= 90 || $angle >= 180,
                'angle_straight' => $angle !== 180.0,
                'angle_reflex' => $angle <= 180 || $angle >= 360,
                'intersecting_lines', 'protractor' => $angle >= 180,
                'protractor_90' => $angle > 90,
                'protractor_270' => $angle > 270,
                'protractor_360' => $angle > 360,
                'rotation' => $angle > 360,
                default => false,
            };
            if ($invalidAngle) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_a' => 'Besar sudut tidak sesuai dengan variasi yang dipilih.',
                ]);
            }
            if (str_starts_with((string) $template, 'protractor')) {
                $angles = $data['stimulus_protractor_angles'] ?? [];
                $span = match ($template) {
                    'protractor_90' => 90,
                    'protractor_270' => 270,
                    'protractor_360' => 360,
                    default => 180,
                };
                if (count($angles) < 2) {
                    throw ValidationException::withMessages([
                        'stimulus_protractor_angles' => 'Busur derajat harus memiliki minimal dua sudut, misalnya x dan y.',
                    ]);
                }
                $totalDegrees = collect($angles)->sum(fn (array $item): float => (float) $item['degrees']);
                if (abs($totalDegrees - $span) > 0.000001) {
                    throw ValidationException::withMessages([
                        'stimulus_protractor_angles' => "Total besar sudut harus sama dengan {$span} derajat.",
                    ]);
                }
                if (collect($angles)->where('asked', true)->count() !== 1) {
                    throw ValidationException::withMessages([
                        'stimulus_protractor_angles' => 'Pilih tepat satu sudut yang ditanyakan.',
                    ]);
                }
            }
            if ($template === 'clock' && ((float) $data['stimulus_svg_dimension_a'] < 0 || (float) $data['stimulus_svg_dimension_a'] > 23 || (float) $data['stimulus_svg_dimension_b'] < 0 || (float) $data['stimulus_svg_dimension_b'] > 59)) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_a' => 'Jam harus 0–23 dan menit harus 0–59.',
                ]);
            }
            if ($template === 'number_line' && (float) $data['stimulus_svg_dimension_b'] <= (float) $data['stimulus_svg_dimension_a']) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Nilai maksimum harus lebih besar dari nilai minimum.',
                ]);
            }
            if ($template === 'scale_bar' && ((float) $data['stimulus_svg_dimension_b'] < 1 || (float) $data['stimulus_svg_dimension_b'] > 12 || floor((float) $data['stimulus_svg_dimension_b']) !== (float) $data['stimulus_svg_dimension_b'])) {
                throw ValidationException::withMessages([
                    'stimulus_svg_dimension_b' => 'Jumlah interval harus bilangan bulat antara 1–12.',
                ]);
            }
        }

        if (($data['stimulus_visual_type'] ?? 'none') === 'table') {
            $columnCount = count($data['stimulus_table_headers']);
            $hasInvalidRow = collect($data['stimulus_table_rows'])->contains(
                fn (array $row): bool => count($row) !== $columnCount,
            );

            if ($hasInvalidRow) {
                throw ValidationException::withMessages([
                    'stimulus_table_rows' => 'Setiap baris tabel harus memiliki jumlah sel yang sama dengan jumlah kolom.',
                ]);
            }
        }

        if (($data['stimulus_visual_type'] ?? 'none') === 'bar_chart' && ($data['stimulus_chart_mode'] ?? 'single') === 'grouped') {
            $seriesCount = count($data['stimulus_chart_series_labels']);
            $hasInvalidCategory = collect($data['stimulus_chart_grouped_categories'])->contains(
                fn (array $category): bool => count($category['values']) !== $seriesCount,
            );
            $seriesLabels = collect($data['stimulus_chart_series_labels'])->map(fn (string $label): string => mb_strtolower(trim($label)));
            $categoryLabels = collect($data['stimulus_chart_grouped_categories'])->pluck('label')->map(fn (string $label): string => mb_strtolower(trim($label)));

            if ($hasInvalidCategory || $seriesLabels->unique()->count() !== $seriesLabels->count() || $categoryLabels->unique()->count() !== $categoryLabels->count()) {
                throw ValidationException::withMessages([
                    'stimulus_chart_grouped_categories' => 'Nama seri dan kategori harus unik, serta setiap kategori harus memiliki nilai untuk seluruh seri.',
                ]);
            }
        }

        if (($data['stimulus_visual_type'] ?? 'none') === 'bar_chart' && isset($data['stimulus_chart_maximum'])) {
            $largestValue = ($data['stimulus_chart_mode'] ?? 'single') === 'grouped'
                ? collect($data['stimulus_chart_grouped_categories'])->flatMap(fn (array $category): array => $category['values'])->max(fn (mixed $value): float => (float) $value)
                : collect($data['stimulus_chart_items'])->max(fn (array $item): float => (float) $item['value']);
            if ((float) $data['stimulus_chart_maximum'] < $largestValue) {
                throw ValidationException::withMessages([
                    'stimulus_chart_maximum' => 'Batas maksimum sumbu Y tidak boleh lebih kecil dari nilai data terbesar.',
                ]);
            }
        }

        if (($data['stimulus_visual_type'] ?? 'none') === 'pictogram') {
            $legendValue = (float) $data['stimulus_pictogram_legend_value'];
            $tooManySymbols = collect($data['stimulus_pictogram_items'])->contains(
                fn (array $item): bool => ((float) $item['value'] / $legendValue) > 40,
            );

            if ($tooManySymbols) {
                throw ValidationException::withMessages([
                    'stimulus_pictogram_items' => 'Setiap kategori maksimal menampilkan 40 simbol. Perbesar nilai tiap simbol.',
                ]);
            }
        }

        if (($data['stimulus_visual_type'] ?? 'none') === 'pie_chart') {
            $data['stimulus_pie_total_mode'] ??= 'custom';
            $data['stimulus_pie_total_asked'] = $data['stimulus_pie_total_mode'] === 'custom'
                && (bool) ($data['stimulus_pie_total_asked'] ?? false);
            $hasExplicitAutoCategory = collect($data['stimulus_pie_items'])->contains(
                fn (array $item): bool => array_key_exists('auto_calculate', $item)
            );
            $lastPieItemIndex = count($data['stimulus_pie_items']) - 1;
            $data['stimulus_pie_items'] = collect($data['stimulus_pie_items'])->map(fn (array $item, int $index): array => [
                ...$item,
                'asked' => (bool) ($item['asked'] ?? false),
                'auto_calculate' => $hasExplicitAutoCategory
                    ? (bool) ($item['auto_calculate'] ?? false)
                    : $index === $lastPieItemIndex,
            ])->all();
            $total = collect($data['stimulus_pie_items'])->sum(fn (array $item): float => (float) $item['value']);
            if ($total <= 0) {
                throw ValidationException::withMessages([
                    'stimulus_pie_items' => 'Diagram lingkaran membutuhkan minimal satu nilai yang lebih besar dari nol.',
                ]);
            }
            $targetTotal = match ($data['stimulus_pie_total_mode']) {
                'percentage' => 100.0,
                'degrees' => 360.0,
                default => (float) ($data['stimulus_pie_total'] ?? $total),
            };
            $data['stimulus_pie_total'] = $targetTotal;
            if (abs($total - $targetTotal) > 0.000001) {
                throw ValidationException::withMessages([
                    'stimulus_pie_items' => "Total seluruh kategori harus sama dengan {$targetTotal}.",
                ]);
            }
            if (collect($data['stimulus_pie_items'])->where('auto_calculate', true)->count() !== 1) {
                throw ValidationException::withMessages([
                    'stimulus_pie_items' => 'Pilih tepat satu kategori yang dihitung otomatis.',
                ]);
            }
        }

        return $data;
    }

    public function visualMetadata(array $data, array $metadata): array
    {
        $metadata['stimulus_text_style'] = [
            'font_family' => $data['stimulus_font_family'] ?? data_get($metadata, 'stimulus_text_style.font_family', 'sans'),
            'font_size' => $data['stimulus_font_size'] ?? data_get($metadata, 'stimulus_text_style.font_size', 'sm'),
            'text_align' => $data['stimulus_text_align'] ?? data_get($metadata, 'stimulus_text_style.text_align', 'left'),
            'line_spacing' => $data['stimulus_line_spacing'] ?? data_get($metadata, 'stimulus_text_style.line_spacing', 'relaxed'),
        ];
        if (($data['stimulus_visual_type'] ?? 'none') === 'table') {
            $metadata['stimulus_visual'] = [
                'type' => 'table',
                'title' => trim($data['stimulus_visual_title'] ?? ''),
                'headers' => collect($data['stimulus_table_headers'])->map(fn (string $header): string => trim($header))->all(),
                'rows' => collect($data['stimulus_table_rows'])->map(
                    fn (array $row): array => collect($row)->map(fn (string $cell): string => trim($cell))->all(),
                )->all(),
            ];
        } elseif (($data['stimulus_visual_type'] ?? 'none') === 'bar_chart') {
            $barChart = [
                'type' => 'bar_chart',
                'title' => trim($data['stimulus_visual_title'] ?? ''),
                'x_axis_label' => trim($data['stimulus_chart_x_axis_label'] ?? ''),
                'y_axis_label' => trim($data['stimulus_chart_y_axis_label'] ?? ''),
                ...(isset($data['stimulus_chart_maximum']) ? ['maximum' => (float) $data['stimulus_chart_maximum']] : []),
            ];
            if (($data['stimulus_chart_mode'] ?? 'single') === 'grouped') {
                $categories = collect($data['stimulus_chart_grouped_categories']);
                $barChart['categories'] = $categories->pluck('label')->map(fn (string $label): string => trim($label))->all();
                $barChart['series'] = collect($data['stimulus_chart_series_labels'])->map(fn (string $label, int $seriesIndex): array => [
                    'label' => trim($label),
                    'values' => $categories->map(fn (array $category): float => (float) $category['values'][$seriesIndex])->all(),
                ])->all();
            } else {
                $barChart['items'] = collect($data['stimulus_chart_items'])->map(fn (array $item): array => [
                    'label' => trim($item['label']),
                    'value' => (float) $item['value'],
                ])->all();
            }
            $metadata['stimulus_visual'] = $barChart;
        } elseif (($data['stimulus_visual_type'] ?? 'none') === 'pictogram') {
            $metadata['stimulus_visual'] = [
                'type' => 'pictogram',
                'title' => trim($data['stimulus_visual_title'] ?? ''),
                'symbol' => trim($data['stimulus_pictogram_symbol']),
                'legend_value' => (float) $data['stimulus_pictogram_legend_value'],
                'unit' => trim($data['stimulus_pictogram_unit'] ?? ''),
                'items' => collect($data['stimulus_pictogram_items'])->map(fn (array $item): array => [
                    'label' => trim($item['label']),
                    'value' => (float) $item['value'],
                ])->all(),
            ];
        } elseif (($data['stimulus_visual_type'] ?? 'none') === 'pie_chart') {
            $metadata['stimulus_visual'] = [
                'type' => 'pie_chart',
                'title' => trim($data['stimulus_visual_title'] ?? ''),
                'unit' => trim($data['stimulus_pie_unit'] ?? ''),
                'total_mode' => $data['stimulus_pie_total_mode'],
                'total' => (float) $data['stimulus_pie_total'],
                'total_asked' => (bool) $data['stimulus_pie_total_asked'],
                'items' => collect($data['stimulus_pie_items'])->map(fn (array $item): array => [
                    'label' => trim($item['label']),
                    'value' => (float) $item['value'],
                    'asked' => (bool) $item['asked'],
                    'auto_calculate' => (bool) $item['auto_calculate'],
                ])->all(),
            ];
        } else {
            unset($metadata['stimulus_visual']);
        }

        $stimulusVisuals = collect([
            ...(isset($metadata['stimulus_visual']) ? [$metadata['stimulus_visual']] : []),
            ...($data['stimulus_visuals_extra'] ?? []),
        ])->values()->all();
        if ($stimulusVisuals !== []) {
            $metadata['stimulus_visuals'] = $stimulusVisuals;
            // Tetap isi kunci lama agar soal dan deployment lama tetap kompatibel.
            $metadata['stimulus_visual'] = $stimulusVisuals[0];
        } else {
            unset($metadata['stimulus_visual'], $metadata['stimulus_visuals']);
        }

        return $metadata;
    }

    public function resolve(Request $request, array $existingMetadata, StimulusImageService $imageService): array
    {
        $data = $this->normalize($request->validate($this->rules()));
        $uploaded = [];
        try {
            $primary = $this->storeStimulusImage($request, $data, $imageService);
            if ($primary) {
                $uploaded[] = $primary;
            }
            $secondary = $this->storeSecondaryStimulusImage($request, $data, $imageService);
            if ($secondary) {
                $uploaded[] = $secondary;
            }
            $additional = $this->storeAdditionalStimulusImages($request, $data, $imageService);
            $uploaded = [...$uploaded, ...$additional];
            $templates = $this->storeAdditionalStimulusTemplates($request, $data);
            $uploaded = [...$uploaded, ...$templates];
            $metadata = $this->withAdditionalStimulusTemplates($this->withAdditionalStimulusImages(
                $this->withSecondaryStimulusImage($this->withStimulusImage($existingMetadata, $data, $primary), $data, $secondary), $data, $additional
            ), $templates);
            $metadata = $this->visualMetadata($data, $metadata);
            $metadata = array_filter($metadata, fn ($key) => in_array($key, ['illustration', 'secondary_illustration', 'additional_illustrations', 'stimulus_text_style', 'stimulus_visual', 'stimulus_visuals'], true), ARRAY_FILTER_USE_KEY);

            return ['illustrations' => app(StimulusAssetService::class)->illustrations($metadata), 'textStyle' => $metadata['stimulus_text_style'], 'uploaded' => $uploaded, 'metadata' => $metadata];
        } catch (Throwable $exception) {
            foreach ($uploaded as $image) {
                $this->deleteStoredIllustration($image);
            }
            throw $exception;
        }
    }

    public function storeStimulusImage(Request $request, array $data, StimulusImageService $imageService): ?array
    {
        if (($data['stimulus_image_source'] ?? null) === 'template') {
            $svg = $this->geometryTemplateRenderer->render(
                $data['stimulus_svg_template'],
                (float) $data['stimulus_svg_dimension_a'],
                isset($data['stimulus_svg_dimension_b']) ? (float) $data['stimulus_svg_dimension_b'] : null,
                trim($data['stimulus_svg_unit'] ?? '') ?: 'cm',
                isset($data['stimulus_svg_dimension_c']) ? (float) $data['stimulus_svg_dimension_c'] : null,
                (float) ($data['stimulus_svg_zoom'] ?? 1),
                (float) ($data['stimulus_svg_offset_x'] ?? 0),
                (float) ($data['stimulus_svg_offset_y'] ?? 0),
                [
                    'fraction_models' => $data['stimulus_fraction_models'] ?? [],
                    'overlays' => $data['stimulus_svg_overlays'] ?? [],
                    'protractor_angles' => $data['stimulus_protractor_angles'] ?? [],
                    'dimension_asked' => [
                        'a' => (bool) ($data['stimulus_svg_dimension_a_asked'] ?? false),
                        'b' => (bool) ($data['stimulus_svg_dimension_b_asked'] ?? false),
                        'c' => (bool) ($data['stimulus_svg_dimension_c_asked'] ?? false),
                    ],
                    'show_area' => (bool) ($data['stimulus_svg_show_area'] ?? false),
                    'area_asked' => (bool) ($data['stimulus_svg_area_asked'] ?? false),
                    'show_perimeter' => (bool) ($data['stimulus_svg_show_perimeter'] ?? false),
                    'perimeter_asked' => (bool) ($data['stimulus_svg_perimeter_asked'] ?? false),
                ],
            );
            $path = 'question-stimuli/'.$request->user()->school_id.'/'.Str::uuid().'.svg';
            Storage::disk('public')->put($path, $svg, ['visibility' => 'public']);

            return [
                'disk' => 'public',
                'path' => $path,
                'mime_type' => 'image/svg+xml',
                'alt' => trim($data['stimulus_image_alt'] ?? '') ?: 'Diagram geometri soal',
                'source' => 'template-svg',
                'template' => $data['stimulus_svg_template'],
                'dimension_a' => (float) $data['stimulus_svg_dimension_a'],
                'dimension_b' => isset($data['stimulus_svg_dimension_b']) ? (float) $data['stimulus_svg_dimension_b'] : null,
                'dimension_c' => isset($data['stimulus_svg_dimension_c']) ? (float) $data['stimulus_svg_dimension_c'] : null,
                'dimension_a_asked' => (bool) ($data['stimulus_svg_dimension_a_asked'] ?? false),
                'dimension_b_asked' => (bool) ($data['stimulus_svg_dimension_b_asked'] ?? false),
                'dimension_c_asked' => (bool) ($data['stimulus_svg_dimension_c_asked'] ?? false),
                'show_area' => (bool) ($data['stimulus_svg_show_area'] ?? false),
                'area_asked' => (bool) ($data['stimulus_svg_area_asked'] ?? false),
                'show_perimeter' => (bool) ($data['stimulus_svg_show_perimeter'] ?? false),
                'perimeter_asked' => (bool) ($data['stimulus_svg_perimeter_asked'] ?? false),
                'unit' => trim($data['stimulus_svg_unit'] ?? '') ?: 'cm',
                'zoom' => (float) ($data['stimulus_svg_zoom'] ?? 1),
                'offset_x' => (float) ($data['stimulus_svg_offset_x'] ?? 0),
                'offset_y' => (float) ($data['stimulus_svg_offset_y'] ?? 0),
                'fraction_models' => $data['stimulus_fraction_models'] ?? null,
                'overlays' => $data['stimulus_svg_overlays'] ?? [],
                'protractor_angles' => $data['stimulus_protractor_angles'] ?? [],
                'display_width' => (int) ($data['stimulus_image_width'] ?? 800),
                'display_height' => (int) ($data['stimulus_image_height'] ?? 450),
                'text_position' => (int) ($data['stimulus_image_position'] ?? 0),
                'document_x' => (float) ($data['stimulus_image_document_x'] ?? 8),
                'document_y' => (float) ($data['stimulus_image_document_y'] ?? 18),
            ];
        }

        $file = $request->file('stimulus_image');

        if ($file === null) {
            return null;
        }

        return [
            ...$imageService->store(
                $file,
                $request->user()->school_id,
                trim($data['stimulus_image_alt'] ?? '') ?: trim($data['title'] ?? '') ?: 'Gambar stimulus soal',
            ),
            'display_width' => (int) ($data['stimulus_image_width'] ?? 800),
            'display_height' => (int) ($data['stimulus_image_height'] ?? 450),
            'text_position' => (int) ($data['stimulus_image_position'] ?? 0),
            'document_x' => (float) ($data['stimulus_image_document_x'] ?? 8),
            'document_y' => (float) ($data['stimulus_image_document_y'] ?? 18),
            'display_zoom' => (float) ($data['stimulus_upload_zoom'] ?? 1),
            'display_offset_x' => (float) ($data['stimulus_upload_offset_x'] ?? 0),
            'display_offset_y' => (float) ($data['stimulus_upload_offset_y'] ?? 0),
        ];
    }

    public function withStimulusImage(array $metadata, array $data, ?array $illustration): array
    {
        if ($illustration !== null) {
            $metadata['illustration'] = $illustration;
        } elseif ($data['remove_stimulus_image'] ?? false) {
            unset($metadata['illustration']);
        } elseif (isset($metadata['illustration']) && trim($data['stimulus_image_alt'] ?? '') !== '') {
            $metadata['illustration']['alt'] = trim($data['stimulus_image_alt']);
        }

        if (isset($metadata['illustration'])) {
            $metadata['illustration']['display_width'] = (int) ($data['stimulus_image_width'] ?? data_get($metadata, 'illustration.display_width', 800));
            $metadata['illustration']['display_height'] = (int) ($data['stimulus_image_height'] ?? data_get($metadata, 'illustration.display_height', 450));
            $metadata['illustration']['text_position'] = (int) ($data['stimulus_image_position'] ?? data_get($metadata, 'illustration.text_position', 0));
            $metadata['illustration']['document_x'] = (float) ($data['stimulus_image_document_x'] ?? data_get($metadata, 'illustration.document_x', 8));
            $metadata['illustration']['document_y'] = (float) ($data['stimulus_image_document_y'] ?? data_get($metadata, 'illustration.document_y', 18));
            if (($metadata['illustration']['source'] ?? null) !== 'template-svg') {
                $metadata['illustration']['display_zoom'] = (float) ($data['stimulus_upload_zoom'] ?? data_get($metadata, 'illustration.display_zoom', 1));
                $metadata['illustration']['display_offset_x'] = (float) ($data['stimulus_upload_offset_x'] ?? data_get($metadata, 'illustration.display_offset_x', 0));
                $metadata['illustration']['display_offset_y'] = (float) ($data['stimulus_upload_offset_y'] ?? data_get($metadata, 'illustration.display_offset_y', 0));
            }
        }

        return $metadata;
    }

    public function storeSecondaryStimulusImage(Request $request, array $data, StimulusImageService $imageService): ?array
    {
        $file = $request->file('stimulus_image_secondary');

        if ($file === null) {
            return null;
        }

        return [
            ...$imageService->store(
                $file,
                $request->user()->school_id,
                trim($data['stimulus_image_secondary_alt'] ?? '') ?: 'Gambar stimulus kedua',
                'stimulus_image_secondary',
            ),
            'display_width' => (int) ($data['stimulus_image_secondary_width'] ?? 320),
            'document_x' => (float) ($data['stimulus_image_secondary_x'] ?? 48),
            'document_y' => (float) ($data['stimulus_image_secondary_y'] ?? 48),
        ];
    }

    public function withSecondaryStimulusImage(array $metadata, array $data, ?array $illustration): array
    {
        if ($illustration !== null) {
            $metadata['secondary_illustration'] = $illustration;
        } elseif ($data['remove_stimulus_image_secondary'] ?? false) {
            unset($metadata['secondary_illustration']);
        }

        if (isset($metadata['secondary_illustration'])) {
            $metadata['secondary_illustration']['alt'] = trim($data['stimulus_image_secondary_alt'] ?? '')
                ?: data_get($metadata, 'secondary_illustration.alt', 'Gambar stimulus kedua');
            $metadata['secondary_illustration']['display_width'] = (int) ($data['stimulus_image_secondary_width'] ?? data_get($metadata, 'secondary_illustration.display_width', 320));
            $metadata['secondary_illustration']['document_x'] = (float) ($data['stimulus_image_secondary_x'] ?? data_get($metadata, 'secondary_illustration.document_x', 48));
            $metadata['secondary_illustration']['document_y'] = (float) ($data['stimulus_image_secondary_y'] ?? data_get($metadata, 'secondary_illustration.document_y', 48));
        }

        return $metadata;
    }

    public function storeAdditionalStimulusImages(Request $request, array $data, StimulusImageService $imageService): array
    {
        $files = $request->file('stimulus_images_additional', []);
        $uploadIndexes = collect($data['stimulus_images_additional_layouts'] ?? [])
            ->where('source', 'upload')
            ->pluck('source_index')
            ->unique();

        return $uploadIndexes->mapWithKeys(function (int $index) use ($files, $request, $imageService): array {
            $file = $files[$index] ?? null;
            if ($file === null) {
                return [];
            }

            return [$index => $imageService->store(
                $file,
                $request->user()->school_id,
                'Gambar stimulus tambahan',
                "stimulus_images_additional.{$index}",
            )];
        })->all();
    }

    public function withAdditionalStimulusImages(array $metadata, array $data, array $uploaded): array
    {
        if (! array_key_exists('stimulus_images_additional_layouts', $data)) {
            return $metadata;
        }

        $existing = $metadata['additional_illustrations'] ?? [];
        $metadata['additional_illustrations'] = collect($data['stimulus_images_additional_layouts'])->map(function (array $layout) use ($existing, $uploaded): ?array {
            $illustration = $layout['source'] === 'existing'
                ? ($existing[$layout['source_index']] ?? null)
                : ($uploaded[$layout['source_index']] ?? null);

            if ($illustration === null) {
                return null;
            }

            return [
                ...$illustration,
                'alt' => trim($layout['alt'] ?? '') ?: ($illustration['alt'] ?? 'Gambar stimulus tambahan'),
                'display_width' => (int) $layout['width'],
                'document_x' => (float) $layout['x'],
                'document_y' => (float) $layout['y'],
            ];
        })->filter()->values()->all();

        if ($metadata['additional_illustrations'] === []) {
            unset($metadata['additional_illustrations']);
        }

        return $metadata;
    }

    public function storeAdditionalStimulusTemplates(Request $request, array $data): array
    {
        return collect($data['stimulus_templates_extra'] ?? [])->map(function (array $template) use ($request): array {
            $svg = $this->geometryTemplateRenderer->render(
                $template['template'],
                (float) $template['dimension_a'],
                isset($template['dimension_b']) && $template['dimension_b'] !== '' ? (float) $template['dimension_b'] : null,
                trim($template['unit'] ?? '') ?: 'cm',
                isset($template['dimension_c']) && $template['dimension_c'] !== '' ? (float) $template['dimension_c'] : null,
                (float) ($template['zoom'] ?? 1),
                (float) ($template['offset_x'] ?? 0),
                (float) ($template['offset_y'] ?? 0),
                [
                    'fraction_models' => $template['fraction_models'] ?? [],
                    'overlays' => $template['overlays'] ?? [],
                    'protractor_angles' => $template['protractor_angles'] ?? [],
                    'dimension_asked' => [
                        'a' => (bool) ($template['dimension_a_asked'] ?? false),
                        'b' => (bool) ($template['dimension_b_asked'] ?? false),
                        'c' => (bool) ($template['dimension_c_asked'] ?? false),
                    ],
                    'show_area' => (bool) ($template['show_area'] ?? false),
                    'area_asked' => (bool) ($template['area_asked'] ?? false),
                    'show_perimeter' => (bool) ($template['show_perimeter'] ?? false),
                    'perimeter_asked' => (bool) ($template['perimeter_asked'] ?? false),
                ],
            );
            $path = 'question-stimuli/'.$request->user()->school_id.'/'.Str::uuid().'.svg';
            Storage::disk('public')->put($path, $svg, ['visibility' => 'public']);

            return [
                'disk' => 'public',
                'path' => $path,
                'mime_type' => 'image/svg+xml',
                'source' => 'template-svg',
                'template' => $template['template'],
                'dimension_a' => (float) $template['dimension_a'],
                'dimension_b' => isset($template['dimension_b']) && $template['dimension_b'] !== '' ? (float) $template['dimension_b'] : null,
                'dimension_c' => isset($template['dimension_c']) && $template['dimension_c'] !== '' ? (float) $template['dimension_c'] : null,
                'dimension_a_asked' => (bool) ($template['dimension_a_asked'] ?? false),
                'dimension_b_asked' => (bool) ($template['dimension_b_asked'] ?? false),
                'dimension_c_asked' => (bool) ($template['dimension_c_asked'] ?? false),
                'show_area' => (bool) ($template['show_area'] ?? false),
                'area_asked' => (bool) ($template['area_asked'] ?? false),
                'show_perimeter' => (bool) ($template['show_perimeter'] ?? false),
                'perimeter_asked' => (bool) ($template['perimeter_asked'] ?? false),
                'unit' => trim($template['unit'] ?? '') ?: 'cm',
                'zoom' => (float) ($template['zoom'] ?? 1),
                'offset_x' => (float) ($template['offset_x'] ?? 0),
                'offset_y' => (float) ($template['offset_y'] ?? 0),
                'fraction_models' => $template['fraction_models'] ?? null,
                'overlays' => $template['overlays'] ?? [],
                'protractor_angles' => $template['protractor_angles'] ?? [],
                'alt' => trim($template['alt'] ?? '') ?: 'Diagram geometri tambahan',
                'display_width' => 800,
                'document_x' => 8,
                'document_y' => 18,
            ];
        })->all();
    }

    public function withAdditionalStimulusTemplates(array $metadata, array $templates): array
    {
        $regularIllustrations = collect($metadata['additional_illustrations'] ?? [])
            ->reject(fn (array $illustration): bool => ($illustration['source'] ?? null) === 'template-svg')
            ->values()
            ->all();
        $metadata['additional_illustrations'] = [...$regularIllustrations, ...$templates];
        if ($metadata['additional_illustrations'] === []) {
            unset($metadata['additional_illustrations']);
        }

        return $metadata;
    }

    public function deleteStoredIllustration(?array $illustration): void
    {
        if ($illustration !== null && ($illustration['source'] ?? null) !== 'library-svg') {
            Storage::disk($illustration['disk'])->delete($illustration['path']);
        }
    }

    public function stimulusSvgTemplates(): array
    {
        return [
            ['value' => 'square', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Persegi', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'rectangle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Persegi panjang', 'dimension_a_label' => 'Panjang', 'dimension_b_label' => 'Lebar'],
            ['value' => 'parallelogram', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Jajar genjang', 'dimension_a_label' => 'Alas', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'trapezoid', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Trapesium', 'dimension_a_label' => 'Sisi sejajar atas', 'dimension_b_label' => 'Sisi sejajar bawah', 'dimension_c_label' => 'Tinggi'],
            ['value' => 'trapezoid_right', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Trapesium siku-siku', 'dimension_a_label' => 'Sisi sejajar atas', 'dimension_b_label' => 'Sisi sejajar bawah', 'dimension_c_label' => 'Tinggi'],
            ['value' => 'trapezoid_isosceles', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Trapesium sama kaki', 'dimension_a_label' => 'Sisi sejajar atas', 'dimension_b_label' => 'Sisi sejajar bawah', 'dimension_c_label' => 'Tinggi'],
            ['value' => 'rhombus', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Belah ketupat', 'dimension_a_label' => 'Diagonal 1', 'dimension_b_label' => 'Diagonal 2'],
            ['value' => 'kite', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'quadrilateral', 'family_label' => 'Segi empat', 'label' => 'Layang-layang', 'dimension_a_label' => 'Diagonal 1', 'dimension_b_label' => 'Diagonal 2'],
            ['value' => 'triangle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'triangle', 'family_label' => 'Segitiga', 'label' => 'Umum', 'dimension_a_label' => 'Alas', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'triangle_right', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'triangle', 'family_label' => 'Segitiga', 'label' => 'Siku-siku', 'dimension_a_label' => 'Alas', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'triangle_isosceles', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'triangle', 'family_label' => 'Segitiga', 'label' => 'Sama kaki', 'dimension_a_label' => 'Alas', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'triangle_equilateral', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'triangle', 'family_label' => 'Segitiga', 'label' => 'Sama sisi', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'triangle_scalene', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'triangle', 'family_label' => 'Segitiga', 'label' => 'Sembarang', 'dimension_a_label' => 'Alas', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'triangle_acute', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'triangle', 'family_label' => 'Segitiga', 'label' => 'Lancip', 'dimension_a_label' => 'Alas', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'triangle_obtuse', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'triangle', 'family_label' => 'Segitiga', 'label' => 'Tumpul', 'dimension_a_label' => 'Alas', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'circle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Jari-jari', 'dimension_a_label' => 'Jari-jari'],
            ['value' => 'circle_diameter', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Diameter', 'dimension_a_label' => 'Diameter'],
            ['value' => 'semicircle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Setengah lingkaran', 'dimension_a_label' => 'Diameter'],
            ['value' => 'quarter_circle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Seperempat lingkaran', 'dimension_a_label' => 'Jari-jari'],
            ['value' => 'circle_sector', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Juring', 'dimension_a_label' => 'Jari-jari', 'dimension_b_label' => 'Sudut pusat (derajat)'],
            ['value' => 'annulus', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Cincin lingkaran', 'dimension_a_label' => 'Jari-jari luar', 'dimension_b_label' => 'Jari-jari dalam'],
            ['value' => 'pentagon', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'polygon', 'family_label' => 'Segi banyak beraturan', 'label' => 'Segi lima', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'hexagon', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'polygon', 'family_label' => 'Segi banyak beraturan', 'label' => 'Segi enam', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'heptagon', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'polygon', 'family_label' => 'Segi banyak beraturan', 'label' => 'Segi tujuh', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'octagon', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'polygon', 'family_label' => 'Segi banyak beraturan', 'label' => 'Segi delapan', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'nonagon', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'polygon', 'family_label' => 'Segi banyak beraturan', 'label' => 'Segi sembilan', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'decagon', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'polygon', 'family_label' => 'Segi banyak beraturan', 'label' => 'Segi sepuluh', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'dodecagon', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'polygon', 'family_label' => 'Segi banyak beraturan', 'label' => 'Segi dua belas', 'dimension_a_label' => 'Panjang sisi'],
            ['value' => 'cube', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'box', 'family_label' => 'Kubus & balok', 'label' => 'Kubus', 'dimension_a_label' => 'Panjang rusuk'],
            ['value' => 'cuboid', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'box', 'family_label' => 'Kubus & balok', 'label' => 'Balok', 'dimension_a_label' => 'Panjang', 'dimension_b_label' => 'Lebar', 'dimension_c_label' => 'Tinggi'],
            ['value' => 'triangular_prism', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'prism', 'family_label' => 'Prisma', 'label' => 'Prisma segitiga', 'dimension_a_label' => 'Alas segitiga', 'dimension_b_label' => 'Tinggi segitiga', 'dimension_c_label' => 'Panjang prisma'],
            ['value' => 'pentagonal_prism', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'prism', 'family_label' => 'Prisma', 'label' => 'Prisma segi lima', 'dimension_a_label' => 'Sisi alas', 'dimension_b_label' => 'Apotema alas', 'dimension_c_label' => 'Panjang prisma'],
            ['value' => 'hexagonal_prism', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'prism', 'family_label' => 'Prisma', 'label' => 'Prisma segi enam', 'dimension_a_label' => 'Sisi alas', 'dimension_b_label' => 'Apotema alas', 'dimension_c_label' => 'Panjang prisma'],
            ['value' => 'triangular_pyramid', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'pyramid', 'family_label' => 'Limas', 'label' => 'Limas segitiga', 'dimension_a_label' => 'Sisi alas', 'dimension_b_label' => 'Tinggi limas'],
            ['value' => 'square_pyramid', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'pyramid', 'family_label' => 'Limas', 'label' => 'Limas segi empat', 'dimension_a_label' => 'Sisi alas', 'dimension_b_label' => 'Tinggi limas'],
            ['value' => 'pentagonal_pyramid', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'pyramid', 'family_label' => 'Limas', 'label' => 'Limas segi lima', 'dimension_a_label' => 'Sisi alas', 'dimension_b_label' => 'Tinggi limas'],
            ['value' => 'hexagonal_pyramid', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'pyramid', 'family_label' => 'Limas', 'label' => 'Limas segi enam', 'dimension_a_label' => 'Sisi alas', 'dimension_b_label' => 'Tinggi limas'],
            ['value' => 'cylinder', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'round', 'family_label' => 'Sisi lengkung', 'label' => 'Tabung', 'dimension_a_label' => 'Jari-jari', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'cone', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'round', 'family_label' => 'Sisi lengkung', 'label' => 'Kerucut', 'dimension_a_label' => 'Jari-jari', 'dimension_b_label' => 'Tinggi'],
            ['value' => 'sphere', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'round', 'family_label' => 'Sisi lengkung', 'label' => 'Bola', 'dimension_a_label' => 'Jari-jari'],
            ['value' => 'hemisphere', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'round', 'family_label' => 'Sisi lengkung', 'label' => 'Setengah bola', 'dimension_a_label' => 'Jari-jari'],
            ['value' => 'parallel_lines', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'lines', 'family_label' => 'Garis & kedudukan', 'label' => 'Garis sejajar', 'dimension_a_label' => 'Jarak antar garis'],
            ['value' => 'perpendicular_lines', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'lines', 'family_label' => 'Garis & kedudukan', 'label' => 'Garis tegak lurus', 'dimension_a_label' => 'Panjang acuan'],
            ['value' => 'intersecting_lines', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'lines', 'family_label' => 'Garis & kedudukan', 'label' => 'Garis berpotongan', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'angle_acute', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'angles', 'family_label' => 'Sudut', 'label' => 'Sudut lancip', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'angle_right', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'angles', 'family_label' => 'Sudut', 'label' => 'Sudut siku-siku', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'angle_obtuse', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'angles', 'family_label' => 'Sudut', 'label' => 'Sudut tumpul', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'angle_straight', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'angles', 'family_label' => 'Sudut', 'label' => 'Sudut lurus', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'angle_reflex', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'angles', 'family_label' => 'Sudut', 'label' => 'Sudut refleks', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'circle_chord', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Tali busur', 'dimension_a_label' => 'Jari-jari', 'dimension_b_label' => 'Panjang tali busur'],
            ['value' => 'circle_segment', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Tembereng', 'dimension_a_label' => 'Jari-jari'],
            ['value' => 'circle_tangent', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'circle', 'family_label' => 'Lingkaran', 'label' => 'Garis singgung', 'dimension_a_label' => 'Jari-jari', 'dimension_b_label' => 'Panjang garis singgung'],
            ['value' => 'composite_square_semicircle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'square', 'subfamily_label' => 'Persegi', 'label' => 'Gabung ½ lingkaran', 'dimension_a_label' => 'Sisi persegi / diameter'],
            ['value' => 'composite_square_quarter_circle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'square', 'subfamily_label' => 'Persegi', 'label' => 'Arsir di luar ¼ lingkaran', 'dimension_a_label' => 'Sisi persegi', 'dimension_b_label' => 'Jari-jari ¼ lingkaran'],
            ['value' => 'composite_square_four_quarters', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'square', 'subfamily_label' => 'Persegi', 'label' => 'Arsir di luar empat ¼ lingkaran', 'dimension_a_label' => 'Sisi persegi'],
            ['value' => 'shaded_square_diagonal', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'square', 'subfamily_label' => 'Persegi', 'label' => 'Arsiran diagonal ½ bagian', 'dimension_a_label' => 'Sisi persegi'],
            ['value' => 'shaded_square_circle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'square', 'subfamily_label' => 'Persegi', 'label' => 'Arsir di luar lingkaran', 'dimension_a_label' => 'Sisi persegi', 'dimension_b_label' => 'Jari-jari lingkaran'],
            ['value' => 'composite_rectangle_semicircle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'rectangle', 'subfamily_label' => 'Persegi panjang', 'label' => 'Gabung ½ lingkaran', 'dimension_a_label' => 'Panjang / diameter', 'dimension_b_label' => 'Tinggi persegi panjang'],
            ['value' => 'composite_stadium', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'rectangle', 'subfamily_label' => 'Persegi panjang', 'label' => 'Gabung dua ½ lingkaran', 'dimension_a_label' => 'Panjang bagian lurus', 'dimension_b_label' => 'Diameter'],
            ['value' => 'composite_rectangle_two_quarters', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'rectangle', 'subfamily_label' => 'Persegi panjang', 'label' => 'Arsir di luar dua ¼ lingkaran', 'dimension_a_label' => 'Panjang', 'dimension_b_label' => 'Lebar / diameter'],
            ['value' => 'composite_l_shape', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'rectangle', 'subfamily_label' => 'Persegi panjang', 'label' => 'Lekukan persegi (bentuk L)', 'dimension_a_label' => 'Panjang total', 'dimension_b_label' => 'Tinggi total', 'dimension_c_label' => 'Ukuran lekukan'],
            ['value' => 'shaded_rectangle_circle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'rectangle', 'subfamily_label' => 'Persegi panjang', 'label' => 'Arsir di luar lingkaran', 'dimension_a_label' => 'Panjang', 'dimension_b_label' => 'Lebar', 'dimension_c_label' => 'Jari-jari lingkaran'],
            ['value' => 'composite_triangle_semicircle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'triangle', 'subfamily_label' => 'Segitiga', 'label' => 'Gabung ½ lingkaran', 'dimension_a_label' => 'Alas / diameter', 'dimension_b_label' => 'Tinggi segitiga'],
            ['value' => 'composite_triangle_rectangle', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'triangle', 'subfamily_label' => 'Segitiga', 'label' => 'Gabung persegi panjang', 'dimension_a_label' => 'Lebar bersama', 'dimension_b_label' => 'Tinggi persegi panjang', 'dimension_c_label' => 'Tinggi segitiga'],
            ['value' => 'shaded_triangle_midsegment', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'triangle', 'subfamily_label' => 'Segitiga', 'label' => 'Arsiran segitiga tengah ¼ bagian', 'dimension_a_label' => 'Alas segitiga besar', 'dimension_b_label' => 'Tinggi segitiga besar'],
            ['value' => 'shaded_circle_square', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'circle', 'subfamily_label' => 'Lingkaran', 'label' => 'Arsir di luar persegi dalam', 'dimension_a_label' => 'Jari-jari lingkaran'],
            ['value' => 'shaded_circle_sector', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'circle', 'subfamily_label' => 'Lingkaran', 'label' => 'Arsiran juring', 'dimension_a_label' => 'Jari-jari', 'dimension_b_label' => 'Sudut pusat (derajat)'],
            ['value' => 'shaded_annulus', 'category' => '2d', 'category_label' => 'Bangun datar (2D)', 'family' => 'composite', 'family_label' => 'Gabungan & arsiran', 'subfamily' => 'circle', 'subfamily_label' => 'Lingkaran', 'label' => 'Arsiran cincin', 'dimension_a_label' => 'Jari-jari luar', 'dimension_b_label' => 'Jari-jari dalam'],
            ['value' => 'fraction_circle', 'category' => 'fraction', 'category_label' => 'Pecahan & perbandingan', 'family' => 'fraction_model', 'family_label' => 'Model pecahan', 'label' => 'Satu lingkaran pecahan', 'dimension_a_label' => 'Pembilang', 'dimension_b_label' => 'Penyebut', 'uses_unit' => false, 'integer_dimensions' => true],
            ['value' => 'fraction_bar', 'category' => 'fraction', 'category_label' => 'Pecahan & perbandingan', 'family' => 'fraction_model', 'family_label' => 'Model pecahan', 'label' => 'Satu batang pecahan', 'dimension_a_label' => 'Pembilang', 'dimension_b_label' => 'Penyebut', 'uses_unit' => false, 'integer_dimensions' => true],
            ['value' => 'fraction_equivalent_circles', 'category' => 'fraction', 'category_label' => 'Pecahan & perbandingan', 'family' => 'fraction_reasoning', 'family_label' => 'Penalaran pecahan', 'label' => 'Perbandingan 2–4 lingkaran', 'dimension_a_label' => 'Pembilang lingkaran pertama', 'dimension_b_label' => 'Penyebut lingkaran pertama', 'dimension_c_label' => 'Jumlah lingkaran', 'uses_unit' => false, 'integer_dimensions' => true, 'custom_fraction_models' => true],
            ['value' => 'fraction_equivalent_bars', 'category' => 'fraction', 'category_label' => 'Pecahan & perbandingan', 'family' => 'fraction_reasoning', 'family_label' => 'Penalaran pecahan', 'label' => 'Tiga batang pecahan senilai', 'dimension_a_label' => 'Pembilang dasar', 'dimension_b_label' => 'Penyebut dasar', 'dimension_c_label' => 'Faktor model ketiga (2–4)', 'uses_unit' => false, 'integer_dimensions' => true],
            ['value' => 'cube_net', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'nets', 'family_label' => 'Jaring-jaring', 'label' => 'Jaring-jaring kubus', 'dimension_a_label' => 'Panjang rusuk'],
            ['value' => 'cuboid_net', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'nets', 'family_label' => 'Jaring-jaring', 'label' => 'Jaring-jaring balok', 'dimension_a_label' => 'Panjang', 'dimension_b_label' => 'Lebar', 'dimension_c_label' => 'Tinggi'],
            ['value' => 'triangular_prism_net', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'nets', 'family_label' => 'Jaring-jaring', 'label' => 'Jaring-jaring prisma segitiga', 'dimension_a_label' => 'Alas segitiga', 'dimension_b_label' => 'Tinggi segitiga', 'dimension_c_label' => 'Panjang prisma'],
            ['value' => 'cylinder_net', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'nets', 'family_label' => 'Jaring-jaring', 'label' => 'Jaring-jaring tabung', 'dimension_a_label' => 'Jari-jari', 'dimension_b_label' => 'Tinggi tabung'],
            ['value' => 'cone_net', 'category' => '3d', 'category_label' => 'Bangun ruang (3D)', 'family' => 'nets', 'family_label' => 'Jaring-jaring', 'label' => 'Jaring-jaring kerucut', 'dimension_a_label' => 'Jari-jari alas', 'dimension_b_label' => 'Garis pelukis'],
            ['value' => 'cartesian_point', 'category' => 'coordinate', 'category_label' => 'Koordinat & transformasi', 'family' => 'cartesian', 'family_label' => 'Koordinat Kartesius', 'label' => 'Titik koordinat', 'dimension_a_label' => 'Koordinat x', 'dimension_b_label' => 'Koordinat y', 'uses_unit' => false, 'allow_signed_dimensions' => true],
            ['value' => 'cartesian_line', 'category' => 'coordinate', 'category_label' => 'Koordinat & transformasi', 'family' => 'cartesian', 'family_label' => 'Koordinat Kartesius', 'label' => 'Persamaan garis', 'dimension_a_label' => 'Gradien (m)', 'dimension_b_label' => 'Konstanta (c)', 'uses_unit' => false, 'allow_signed_dimensions' => true],
            ['value' => 'translation', 'category' => 'coordinate', 'category_label' => 'Koordinat & transformasi', 'family' => 'transform', 'family_label' => 'Transformasi', 'label' => 'Translasi', 'dimension_a_label' => 'Geser x', 'dimension_b_label' => 'Geser y', 'uses_unit' => false, 'allow_signed_dimensions' => true],
            ['value' => 'reflection', 'category' => 'coordinate', 'category_label' => 'Koordinat & transformasi', 'family' => 'transform', 'family_label' => 'Transformasi', 'label' => 'Refleksi terhadap x = a', 'dimension_a_label' => 'Nilai a', 'uses_unit' => false, 'allow_signed_dimensions' => true],
            ['value' => 'rotation', 'category' => 'coordinate', 'category_label' => 'Koordinat & transformasi', 'family' => 'transform', 'family_label' => 'Transformasi', 'label' => 'Rotasi', 'dimension_a_label' => 'Sudut rotasi', 'uses_unit' => false],
            ['value' => 'dilation', 'category' => 'coordinate', 'category_label' => 'Koordinat & transformasi', 'family' => 'transform', 'family_label' => 'Transformasi', 'label' => 'Dilatasi', 'dimension_a_label' => 'Faktor skala', 'uses_unit' => false],
            ['value' => 'ruler', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'length', 'family_label' => 'Panjang & skala', 'label' => 'Penggaris', 'dimension_a_label' => 'Panjang benda'],
            ['value' => 'number_line', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'length', 'family_label' => 'Panjang & skala', 'label' => 'Garis bilangan', 'dimension_a_label' => 'Nilai minimum', 'dimension_b_label' => 'Nilai maksimum', 'uses_unit' => false, 'allow_signed_dimensions' => true],
            ['value' => 'scale_bar', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'length', 'family_label' => 'Panjang & skala', 'label' => 'Skala batang', 'dimension_a_label' => 'Nilai total', 'dimension_b_label' => 'Jumlah interval'],
            ['value' => 'clock', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'time_angle', 'family_label' => 'Waktu & sudut', 'label' => 'Jam analog', 'dimension_a_label' => 'Jam (0–23)', 'dimension_b_label' => 'Menit (0–59)', 'uses_unit' => false, 'allow_signed_dimensions' => true],
            ['value' => 'protractor_90', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'time_angle', 'family_label' => 'Waktu & sudut', 'label' => 'Busur derajat 90°', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'protractor', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'time_angle', 'family_label' => 'Waktu & sudut', 'label' => 'Busur derajat 180°', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'protractor_270', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'time_angle', 'family_label' => 'Waktu & sudut', 'label' => 'Busur derajat 270°', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
            ['value' => 'protractor_360', 'category' => 'measurement', 'category_label' => 'Pengukuran', 'family' => 'time_angle', 'family_label' => 'Waktu & sudut', 'label' => 'Busur derajat 360°', 'dimension_a_label' => 'Besar sudut', 'uses_unit' => false],
        ];
    }
}

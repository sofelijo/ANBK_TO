<?php

namespace App\Services;

class StimulusFontNormalizer
{
    public function richText(?string $text): ?string
    {
        if ($text === null || ! str_starts_with($text, '<!--toa-rich-->')) {
            return $text;
        }

        // Change only inline font-family declarations; preserve markup and other formatting.
        return preg_replace_callback('/(<[^>]+\sstyle\s*=\s*)([\'"])(.*?)\2/isu', function (array $match): string {
            $style = preg_replace('/(?:^|(?<=;))\s*font-family\s*:[^;]*(?:;|$)/i', ';', $match[3]);
            $style = trim($style, " ;\t\n\r\0\x0B");

            return $match[1].$match[2].$style.$match[2];
        }, $text);
    }

    public function metadata(array $metadata): array
    {
        $style = is_array($metadata['stimulus_text_style'] ?? null) ? $metadata['stimulus_text_style'] : [];
        $metadata['stimulus_text_style'] = [...$style, 'font_family' => 'sans'];

        return $metadata;
    }

    public function payload(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if ($key === 'stimulus_text_style' && is_array($value)) {
                $payload[$key] = [...$value, 'font_family' => 'sans'];
            } elseif ($key === 'stimulus_font_family') {
                $payload[$key] = 'sans';
            } elseif (in_array($key, ['stimulus', 'story'], true) && is_string($value)) {
                $payload[$key] = $this->richText($value);
            } elseif ($key === 'story_paragraphs' && is_array($value)) {
                $payload[$key] = array_map(fn ($part) => is_string($part) ? $this->richText($part) : $part, $value);
            } elseif (is_array($value)) {
                $payload[$key] = $this->payload($value);
            }
        }

        return $payload;
    }

    public function snapshot(array $snapshot): array
    {
        $snapshot = $this->payload($snapshot);
        $snapshot['metadata'] = $this->metadata(is_array($snapshot['metadata'] ?? null) ? $snapshot['metadata'] : []);

        return $snapshot;
    }
}

<?php

namespace App\Services;

use App\Models\ApplicationSetting;

class AssessmentSpecialDayService
{
    public const SETTINGS_KEY = 'assessment_special_days';

    /** @return array<int, array{date: string, assessment_ids: array<int, int>}> */
    public function days(): array
    {
        return json_decode(ApplicationSetting::query()->where('key', self::SETTINGS_KEY)->value('value') ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }

    public function unavailableReason(string $date, int $assessmentId): ?string
    {
        foreach ($this->days() as $day) {
            if ($day['date'] === $date && ! in_array($assessmentId, $day['assessment_ids'], true)) {
                return 'Tanggal ini merupakan hari khusus untuk paket lain. Pilih tanggal atau paket yang diizinkan.';
            }
        }

        return null;
    }
}

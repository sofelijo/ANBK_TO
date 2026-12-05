<?php

namespace App\Console\Commands;

use App\Enums\AiGenerationStatus;
use App\Enums\AiGenerationType;
use App\Models\AiGeneration;
use App\Services\AI\StoryIllustrationService;
use App\Services\PeakTrafficAccess;
use Illuminate\Console\Command;

class PollAiImageBatches extends Command
{
    protected $signature = 'ai:poll-image-batches';

    protected $description = 'Memeriksa batch ilustrasi Gemini yang masih diproses';

    public function handle(StoryIllustrationService $service): int
    {
        if (app(PeakTrafficAccess::class)->peakWindow()) {
            $this->info('Pekerjaan non-ujian dijeda sampai pukul 12.30 WIB.');

            return self::SUCCESS;
        }

        AiGeneration::query()
            ->where('type', AiGenerationType::StoryIllustration)
            ->where('status', AiGenerationStatus::Processing)
            ->where('updated_at', '>=', now()->subDays(2))
            ->each(fn (AiGeneration $generation) => $service->refresh($generation));

        return self::SUCCESS;
    }
}

<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Assessment;

class SubAdminContentAccess
{
    public function restricted(): bool
    {
        return request()->user()?->hasRole(UserRole::SubAdmin) ?? false;
    }

    public function lockedAssessmentIds(): array
    {
        return $this->remember('assessments', fn () => Assessment::query()->pluck('id')->all());
    }

    private function remember(string $key, callable $resolve): array
    {
        $key = 'sub_admin_content.'.$key;
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, $resolve());
        }

        return request()->attributes->get($key);
    }
}

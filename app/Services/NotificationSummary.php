<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

class NotificationSummary
{
    public function for(User $user): array
    {
        return Cache::remember($this->key($user->id), 30, fn (): array => [
            'unread_count' => $user->unreadNotifications()->count(),
            'items' => $user->notifications()->latest()->limit(8)
                ->get(['id', 'data', 'read_at', 'created_at'])
                ->map(fn ($notification): array => [
                    'id' => $notification->id,
                    'title' => data_get($notification->data, 'title', 'Notifikasi'),
                    'message' => data_get($notification->data, 'message', ''),
                    'kind' => data_get($notification->data, 'kind', 'info'),
                    'read_at' => $notification->read_at?->toISOString(),
                    'created_at' => $notification->created_at?->toISOString(),
                ])->all(),
        ]);
    }

    public function forget(int $userId): void
    {
        Cache::forget($this->key($userId));
    }

    private function key(int $userId): string
    {
        return 'toa:notifications:v1:'.$userId;
    }
}

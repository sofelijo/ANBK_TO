<?php

namespace App\Services;

use App\Enums\AttemptStatus;
use App\Models\Attempt;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

class StudentPresenceSnapshots
{
    public const SECONDS = 30;

    public static function key(int $studentId): string
    {
        return 'student-presence-view:v1:'.$studentId;
    }

    public function many(Collection $students): array
    {
        $keys = $students->flatMap(fn (User $student): array => [
            'student-presence:'.$student->id, self::key($student->id),
        ])->all();
        $cached = Cache::many($keys);
        $refreshCache = app(ManualRefreshCache::class);
        $signatures = [];
        $missing = $students->filter(function (User $student) use ($cached, $refreshCache, &$signatures): bool {
            $presence = $cached['student-presence:'.$student->id] ?? null;
            // Heartbeat changes, logout, revocation, and deactivation supersede stale snapshots.
            $signatures[$student->id] = $this->signature($student, $presence);

            return ! $refreshCache->matches($cached[self::key($student->id)] ?? null, $signatures[$student->id]);
        });
        // One batched relation load for directory cache misses, not one query per student.
        $missing->loadMissing(['attempts' => fn ($query) => $query->where('status', AttemptStatus::InProgress)
            ->with('assessment:id,title,duration_minutes')]);

        $result = [];
        foreach ($students as $student) {
            $result[$student->id] = $refreshCache->get(self::key($student->id), self::SECONDS,
                fn (): array => $this->data($student, $cached['student-presence:'.$student->id] ?? null),
                $signatures[$student->id]);
        }

        return $result;
    }

    /** Match all filtered candidates before pagination, without loading question/answer data. */
    public function matchingIds(Builder $query, string $activity): array
    {
        $ids = [];
        (clone $query)->select(['users.id', 'users.is_active', 'users.student_session_version', 'users.last_login_at'])
            ->chunkById(500, function (Collection $students) use ($activity, &$ids): void {
                $keys = $students->flatMap(fn (User $student): array => ['student-presence:'.$student->id, self::key($student->id)])->all();
                $cached = Cache::many($keys);
                $refreshCache = app(ManualRefreshCache::class);
                $uncachedWorking = [];
                foreach ($students as $student) {
                    $presence = $cached['student-presence:'.$student->id] ?? null;
                    $snapshot = $cached[self::key($student->id)] ?? null;
                    if ($refreshCache->matches($snapshot, $this->signature($student, $presence))) {
                        $online = $snapshot['data']['is_online'];
                        $working = $snapshot['data']['working_on'] !== null;
                    } else {
                        $online = $student->is_active && $presence
                            && ($presence['version'] ?? null) === (int) $student->student_session_version
                            && ($presence['seen_at'] ?? 0) > now()->subMinutes(5)->timestamp;
                        $working = false;
                        if ($activity === 'working' && $online && ! empty($presence['attempt_id'])) {
                            $uncachedWorking[$student->id] = $presence['attempt_id'];
                        }
                    }
                    if (($activity === 'online' && $online) || ($activity === 'offline' && ! $online)
                        || ($activity === 'working' && $working)) {
                        $ids[] = $student->id;
                    }
                }
                if ($uncachedWorking !== []) {
                    $attempts = Attempt::query()->where('status', AttemptStatus::InProgress)
                        ->whereIn('user_id', array_keys($uncachedWorking))->whereIn('public_id', array_values($uncachedWorking))
                        ->with('assessment:id,duration_minutes')->get(['id', 'user_id', 'public_id', 'assessment_id', 'started_at', 'deadline_at']);
                    foreach ($attempts as $attempt) {
                        if (($uncachedWorking[$attempt->user_id] ?? null) === $attempt->public_id && ! $attempt->isExpired()) {
                            $ids[] = $attempt->user_id;
                        }
                    }
                }
            }, 'users.id', 'id');

        return $ids;
    }

    private function signature(User $student, ?array $presence): string
    {
        return hash('sha256', json_encode([
            $presence, $student->is_active, $student->student_session_version, $student->last_login_at,
        ], JSON_THROW_ON_ERROR));
    }

    private function data(User $student, ?array $presence): array
    {
        $valid = $student->is_active && $presence
            && ($presence['version'] ?? null) === (int) $student->student_session_version;
        $online = $valid && ($presence['seen_at'] ?? 0) > now()->subMinutes(5)->timestamp;
        $working = $online ? $student->attempts->first(fn ($attempt) => $attempt->public_id === ($presence['attempt_id'] ?? null)
            && ! $attempt->isExpired()) : null;

        return [
            'student_id' => $student->id,
            'is_online' => (bool) $online,
            'working_on' => $working?->assessment->title,
            'last_seen_at' => $valid && isset($presence['seen_at']) ? now()->setTimestamp($presence['seen_at'])->toIso8601String() : null,
            'last_login_at' => $student->last_login_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\Attempt;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ExamPacketService
{
    public function eligible(Assessment $assessment): bool
    {
        return (bool) config('exam_packets.enabled')
            && data_get($assessment->settings, 'selection_mode', 'manual') === 'manual';
    }

    /** Cache identity is derived from the actual frozen snapshots, including old attempts. */
    public function packet(Assessment|Attempt $owner): ?array
    {
        $assessment = $owner instanceof Attempt ? $owner->assessment : $owner;
        if (! $this->eligible($assessment)) {
            return null;
        }
        $table = $owner instanceof Attempt ? 'attempt_question' : 'assessment_question';
        $foreignKey = $owner instanceof Attempt ? 'attempt_id' : 'assessment_id';
        $query = DB::table($table.' as pivot')
            ->join('questions as q', 'q.id', '=', 'pivot.question_id')
            ->leftJoin('competencies as c', 'c.id', '=', 'q.competency_id')
            ->leftJoin('subjects as s', 's.id', '=', 'c.subject_id')
            ->leftJoin('ai_generations as g', 'g.id', '=', 'q.story_generation_id')
            ->where('pivot.'.$foreignKey, $owner->id)->orderBy('pivot.position')
            ->select(['pivot.question_id', 'pivot.position', 's.code as subject_code']);
        if (DB::connection()->getDriverName() === 'pgsql') {
            // Return only short hashes from PostgreSQL, never every snapshot on a warm read.
            $query->selectRaw('md5(CAST(pivot.snapshot AS text)) as snapshot_hash, md5(CAST(g.request_payload AS text)) as generation_hash');
        } else {
            $query->addSelect(['pivot.snapshot', 'g.request_payload as generation_payload']);
        }
        $rows = $query->get()->map(function ($row): array {
            $snapshot = $row->snapshot ?? null;

            return [
                'id' => (int) $row->question_id,
                'position' => (int) $row->position,
                'subject' => $row->subject_code,
                'generation' => $row->generation_hash ?? md5($row->generation_payload ?? ''),
                'hash' => $row->snapshot_hash ?? ($snapshot ? md5($snapshot) : null),
            ];
        })->all();
        if ($rows === [] || collect($rows)->contains(fn ($row) => $row['hash'] === null)) {
            return null;
        }

        // Changing presentation code or APP_KEY also invalidates cached artifacts.
        $schema = hash_file('sha256', app_path('Services/StudentQuestionPresenter.php')).hash_file('sha256', app_path('Services/QuestionOrderService.php'));
        $identity = hash('sha256', json_encode([$schema, hash('sha256', config('app.key')), $rows], JSON_THROW_ON_ERROR));
        $cacheKey = 'toa:exam-packet:v1:'.$identity;
        $cached = Cache::get($cacheKey);
        if ($cached && Storage::disk('public')->exists($cached['path'])) {
            return $cached;
        }

        $lock = Cache::lock($cacheKey.':build', 120);
        // Avoid a queue of expensive rebuilds. Other callers can use the inline fallback.
        if (! $lock->get()) {
            return null;
        }
        try {
            $cached = Cache::get($cacheKey);
            if ($cached && Storage::disk('public')->exists($cached['path'])) {
                return $cached;
            }
            $packet = $this->build($owner->questions(), $rows);
            if ($packet) {
                Cache::put($cacheKey, $packet, now()->addDays(config('exam_packets.cache_days')));
            }

            return $packet;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        } finally {
            $lock->release();
        }
    }

    private function build(BelongsToMany $relation, array $expectedRows): ?array
    {
        $questions = $relation->with(['options', 'competency.subject', 'storyGeneration:id,request_payload'])->get();
        if ($questions->count() !== count($expectedRows)) {
            return null;
        }
        $base = [];
        $groups = [];
        $orders = [];
        foreach ($questions as $index => $question) {
            $snapshot = $question->pivot->snapshot;
            $snapshotHash = is_string($snapshot) ? md5($snapshot) : md5(json_encode($snapshot));
            // Never publish a bundle assembled across two concurrent package revisions.
            if ($question->id !== $expectedRows[$index]['id'] || $snapshotHash !== $expectedRows[$index]['hash']) {
                return null;
            }
            $row = app(StudentQuestionPresenter::class)->present($question, $index);
            unset($row['response'], $row['position']);
            $row = json_decode(json_encode($row, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            $groups[$question->id] = app(QuestionOrderService::class)->groupKey($question);
            $orders[$question->id] = [
                'options' => array_column($row['options'], 'id'),
                'matching' => array_column($row['matching']['right_items'] ?? [], 'id'),
                'matrix' => array_column($row['matrix']['columns'] ?? [], 'id'),
            ];
            // Independent canonical order must not preserve matching pair alignment.
            if ($row['matching']) {
                usort($row['matching']['right_items'], fn ($a, $b) => strcmp(hash('sha256', 'packet:'.$a['id']), hash('sha256', 'packet:'.$b['id'])));
            }
            $base[] = $row;
        }
        $plaintext = json_encode(['schema' => 1, 'questions' => $base], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = hash('sha256', $plaintext);
        $key = hash_hmac('sha256', 'toa-exam-packet:v1:'.$version, config('app.key'), true);
        $iv = substr(hash_hmac('sha256', 'iv:'.$version, $key, true), 0, 12);
        // Key and nonce are content-derived: identical plaintext is immutable across rebuilds.
        $encrypted = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $version);
        if ($encrypted === false) {
            throw new RuntimeException('Paket soal belum dapat disiapkan.');
        }
        $bytes = $encrypted.$tag;
        $blobHash = hash('sha256', $bytes);
        $path = 'exam-packets/v1/'.$blobHash.'.bin';
        if (! Storage::disk('public')->exists($path)) {
            $temporary = $path.'.'.Str::uuid().'.tmp';
            if (! Storage::disk('public')->put($temporary, $bytes) || ! Storage::disk('public')->move($temporary, $path)) {
                Storage::disk('public')->delete($temporary);
                throw new RuntimeException('Paket soal belum dapat disimpan.');
            }
        }

        return [
            'path' => $path,
            'descriptor' => [
                'version' => $version, 'hash' => $blobHash, 'key' => base64_encode($key),
                'iv' => base64_encode($iv), 'url' => '/storage/'.$path, 'bytes' => strlen($bytes),
            ],
            'ids' => array_column($base, 'id'), 'groups' => $groups, 'orders' => $orders,
        ];
    }

    public function personalized(array $packet, Attempt $attempt): array
    {
        $ids = $packet['ids'];
        $settings = $attempt->assessment->settings;
        if (data_get($settings, 'shuffle_questions', false)) {
            $groups = collect($ids)->groupBy(fn ($id) => $packet['groups'][$id]);
            $ids = $groups->sortBy(fn ($rows, $group) => hash('sha256', $attempt->public_id.':'.$group))->flatten()->all();
        }
        $orders = $packet['orders'];
        if (data_get($settings, 'shuffle_options', false)) {
            foreach ($orders as $id => &$order) {
                foreach (['options' => 'option', 'matching' => 'match', 'matrix' => 'matrix'] as $field => $label) {
                    usort($order[$field], fn ($a, $b) => strcmp(
                        hash('sha256', "{$attempt->public_id}:question:{$id}:{$label}:{$a}"),
                        hash('sha256', "{$attempt->public_id}:question:{$id}:{$label}:{$b}"),
                    ));
                }
            }
            unset($order);
        }

        return [...$packet['descriptor'], 'order' => $ids, 'choices' => $orders];
    }
}

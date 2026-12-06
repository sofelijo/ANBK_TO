<?php

namespace Tests\Feature;

use App\Services\GradingWaitEstimate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class GradingWaitEstimateCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_history_is_cached_and_the_aggregate_runs_once_per_window(): void
    {
        Cache::flush();
        DB::enableQueryLog();
        $this->assertNull(app(GradingWaitEstimate::class)->seconds());
        $this->assertNull(app(GradingWaitEstimate::class)->seconds());
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'competency_results'));
        $this->assertCount(1, $queries);
        $this->travel(31)->seconds();
        $this->assertNull(app(GradingWaitEstimate::class)->seconds());
        $queries = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'competency_results'));
        DB::disableQueryLog();
        $this->assertCount(2, $queries);
    }

    public function test_a_busy_estimate_lock_does_not_start_another_aggregate_query(): void
    {
        Cache::flush();
        $lock = Cache::lock(GradingWaitEstimate::CACHE_KEY.':lock', 60);
        $this->assertTrue($lock->get());
        DB::enableQueryLog();
        try {
            app(GradingWaitEstimate::class)->seconds();
            $this->fail('A concurrent estimate must not rebuild while its lock is held.');
        } catch (HttpException $exception) {
            $this->assertSame(429, $exception->getStatusCode());
            $this->assertSame('3', $exception->getHeaders()['Retry-After']);
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            $lock->release();
        }
        $this->assertNull(app(GradingWaitEstimate::class)->seconds());
    }
}

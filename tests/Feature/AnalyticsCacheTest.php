<?php

namespace Tests\Feature;

use App\Services\AnalyticsCache;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AnalyticsCacheTest extends TestCase
{
    public function test_fresh_snapshots_and_empty_results_are_reused_until_expiry(): void
    {
        $cache = app(AnalyticsCache::class);
        $calls = 0;
        $resolve = function () use (&$calls): array {
            return ['count' => ++$calls];
        };

        $this->assertSame(['count' => 1], $cache->remember('test', 120, $resolve));
        $this->assertSame(['count' => 1], $cache->remember('test', 120, $resolve));
        $this->travel(121)->seconds();
        $this->assertSame(['count' => 2], $cache->remember('test', 120, $resolve));
        $this->assertSame(2, $calls);

        $cache->remember('empty', 120, fn () => null);
        $this->assertNull($cache->remember('empty', 120, function (): void {
            $this->fail('A cached empty result must not be recomputed.');
        }));
    }

    public function test_readers_use_stale_snapshot_while_one_request_holds_the_refresh_lock(): void
    {
        $cache = app(AnalyticsCache::class);
        $cache->remember('shared', 120, fn () => ['count' => 1]);
        $this->travel(121)->seconds();
        $lock = Cache::lock('toa:analytics:v1:shared:lock', 120);
        $this->assertTrue($lock->get());

        try {
            $this->assertSame(['count' => 1], $cache->remember('shared', 120, function (): void {
                $this->fail('Concurrent readers must not start another calculation.');
            }));
        } finally {
            $lock->release();
        }

        $this->assertSame(['count' => 2], $cache->remember('shared', 120, fn () => ['count' => 2]));
    }

    public function test_cold_contention_does_not_start_another_expensive_calculation(): void
    {
        $lock = Mockery::mock(Lock::class);
        Cache::shouldReceive('get')->once()->andReturnNull();
        Cache::shouldReceive('lock')->once()->andReturn($lock);
        $lock->shouldReceive('get')->once()->andReturnFalse();
        $lock->shouldReceive('block')->with(3)->once()->andThrow(new LockTimeoutException);

        try {
            app(AnalyticsCache::class)->remember('cold', 120, function (): void {
                $this->fail('A concurrent cold request must not duplicate the calculation.');
            });
            $this->fail('A busy cold snapshot must return a retry response.');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertSame('3', $exception->getHeaders()['Retry-After']);
        }
    }

    public function test_failed_calculations_release_the_lock_and_can_be_retried(): void
    {
        $cache = app(AnalyticsCache::class);
        try {
            $cache->remember('failure', 120, fn () => throw new \RuntimeException('calculation failed'));
        } catch (\RuntimeException) {
            $this->assertSame(['ok' => true], $cache->remember('failure', 120, fn () => ['ok' => true]));
        }
    }
}

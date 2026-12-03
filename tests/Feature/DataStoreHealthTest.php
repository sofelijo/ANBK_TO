<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;

class DataStoreHealthTest extends TestCase
{
    public function test_health_checks_can_be_enabled_for_the_second_server(): void
    {
        config(['app.healthcheck_data_stores' => true]);
        DB::shouldReceive('select')->once()->with('SELECT 1')->andReturn([]);
        $redis = Mockery::mock();
        $redis->shouldReceive('ping')->once()->andReturn('PONG');
        Redis::shouldReceive('connection')->once()->withNoArgs()->andReturn($redis);

        $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
    }

    public function test_database_failure_removes_the_backend_without_exposing_credentials(): void
    {
        config(['app.healthcheck_data_stores' => true, 'app.debug' => false]);
        DB::shouldReceive('select')->twice()->with('SELECT 1')
            ->andThrow(new \RuntimeException('password=private-database-password'));
        Redis::shouldReceive('connection')->never();

        $this->getJson('/up')->assertStatus(500)->assertExactJson(['status' => 'down']);
        $this->get('/up')->assertStatus(500)->assertDontSee('private-database-password');
    }

    public function test_redis_failure_removes_the_backend(): void
    {
        config(['app.healthcheck_data_stores' => true, 'app.debug' => false]);
        DB::shouldReceive('select')->once()->with('SELECT 1')->andReturn([]);
        $redis = Mockery::mock();
        $redis->shouldReceive('ping')->once()->andThrow(new \RuntimeException('Redis unavailable'));
        Redis::shouldReceive('connection')->once()->withNoArgs()->andReturn($redis);

        $this->getJson('/up')->assertStatus(500)->assertExactJson(['status' => 'down']);
    }

    public function test_existing_liveness_check_does_not_require_redis(): void
    {
        config(['app.healthcheck_data_stores' => false]);
        DB::shouldReceive('select')->never();
        Redis::shouldReceive('connection')->never();

        $this->getJson('/up')->assertOk()->assertExactJson(['status' => 'up']);
    }
}

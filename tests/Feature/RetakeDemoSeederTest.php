<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Attempt;
use App\Models\RetakeRequest;
use App\Models\User;
use Database\Seeders\RetakeDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetakeDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_is_ready_for_requests_and_rerunning_preserves_trial_decisions(): void
    {
        $this->seed(RetakeDemoSeeder::class);
        $this->seed(RetakeDemoSeeder::class);
        $this->assertSame(13, User::count());
        $this->assertSame(2, Assessment::count());
        $this->assertSame(20, Attempt::count());
        $this->assertSame(1, RetakeRequest::count());
        $submission = RetakeRequest::sole();
        $this->assertSame('pending', $submission->status);
        $this->assertCount(3, $submission->students);
        $this->assertCount(5, Attempt::firstOrFail()->questions);
        $this->assertCount(5, Attempt::firstOrFail()->answers);
        $this->assertArrayHasKey('option_ids', Attempt::firstOrFail()->answers->first()->response);

        $this->actingAs(User::where('email', 'admin.ulang@toa.local')->firstOrFail())
            ->patch(route('retakes.review', $submission), ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->seed(RetakeDemoSeeder::class);
        $this->assertSame('approved', $submission->fresh()->status);
        $this->assertSame(17, Attempt::count());
        $this->assertSame(20, Attempt::withoutGlobalScope('current')->count());
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use App\Services\AdminSchoolDirectoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminSchoolDirectoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['admin_sso.enabled' => true, 'admin_sso.issuer' => 'https://admin.example.com',
            'admin_sso.redirect_uri' => 'https://toa.example.com/auth/sso/admin/callback',
            'admin_sso.client_secret' => str_repeat('s', 40)]);
        Http::preventStrayRequests();
    }

    private function source(array $overrides = []): array
    {
        return array_replace(['id' => 123, 'npsn' => '20100001', 'name' => 'SDN TOA Nusantara', 'kecamatan' => 'KOJA', 'jenjang' => 'SD'], $overrides);
    }

    public function test_sync_fills_placeholder_name_and_subdistrict_from_an_exact_npsn_match_and_preserves_other_data(): void
    {
        $school = School::create(['name' => 'Sekolah NPSN 20100001', 'npsn' => '20100001', 'settings' => ['address' => 'Jalan Pendidikan']]);
        Http::fake(['admin.example.com/*' => Http::response([$this->source(['npsn' => '20100002']), $this->source()])]);
        $this->assertSame('updated', app(AdminSchoolDirectoryService::class)->sync($school));
        $this->assertSame('SDN TOA Nusantara', $school->name);
        $this->assertSame('Koja', $school->subdistrict);
        $this->assertSame('Jalan Pendidikan', $school->settings['address']);
        $this->assertSame(123, $school->settings['admin_directory']['source_id']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'school.synced_from_admin_directory', 'auditable_id' => $school->id]);
        Http::assertSent(fn ($request) => $request['q'] === '20100001');
    }

    public function test_sync_never_overwrites_existing_name_or_valid_subdistrict(): void
    {
        $school = School::create(['name' => 'Nama dari Operator', 'npsn' => '20100001', 'subdistrict' => 'Cilincing']);
        Http::fake(['admin.example.com/*' => Http::response([$this->source()])]);
        $this->assertSame('unchanged', app(AdminSchoolDirectoryService::class)->sync($school));
        $this->assertSame('Nama dari Operator', $school->fresh()->name);
        $this->assertSame('Cilincing', $school->fresh()->subdistrict);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_unmatched_npsn_invalid_response_and_unavailable_source_never_change_school_data(): void
    {
        $school = School::create(['name' => 'Sekolah NPSN 20100001', 'npsn' => '20100001']);
        foreach ([[$this->source(['npsn' => '20100002'])], [$this->source(['name' => null])], ['error' => 'unavailable']] as $response) {
            Http::fake(['admin.example.com/*' => Http::response($response)]);
            $this->assertContains(app(AdminSchoolDirectoryService::class)->sync($school), ['not_found', 'unavailable']);
        }
        Http::fake(fn () => throw new ConnectionException('Offline'));
        $this->assertSame('unavailable', app(AdminSchoolDirectoryService::class)->sync($school));
        $this->assertSame('Sekolah NPSN 20100001', $school->fresh()->name);
        $this->assertNull($school->fresh()->subdistrict);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_command_completes_old_school_records_without_operator_login(): void
    {
        $school = School::create(['name' => 'Sekolah NPSN 20100001', 'npsn' => '20100001']);
        School::create(['name' => 'Sekolah Lengkap', 'npsn' => '20100002', 'subdistrict' => 'Koja']);
        Http::fake(['admin.example.com/*' => Http::response([$this->source()])]);
        $this->artisan('schools:sync-admin-directory')->expectsOutput('updated: 1')->assertSuccessful();
        $this->assertSame('Koja', $school->fresh()->subdistrict);
        Http::assertSentCount(1);
    }

    public function test_admin_can_resync_a_school_and_other_roles_cannot(): void
    {
        $school = School::create(['name' => 'Sekolah NPSN 20100001', 'npsn' => '20100001']);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        Http::fake(['admin.example.com/*' => Http::response([$this->source()])]);
        $this->actingAs($admin)->from(route('admin.school-subdistricts.index'))
            ->post(route('admin.school-subdistricts.sync', $school))->assertRedirect(route('admin.school-subdistricts.index'));
        $this->assertSame('Koja', $school->fresh()->subdistrict);
        $operator = User::factory()->create(['role' => UserRole::Operator, 'school_id' => $school->id]);
        $this->actingAs($operator)->post(route('admin.school-subdistricts.sync', $school))->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_registration_uses_admin_directory_instead_of_leaving_a_placeholder_school(): void
    {
        Http::fake(['admin.example.com/*' => Http::response([$this->source()])]);
        $this->post(route('register'), [
            'account_type' => 'teacher', 'name' => 'Guru TOA', 'email' => 'guru-toa@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123', 'npsn' => '20100001',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('schools', ['npsn' => '20100001', 'name' => 'SDN TOA Nusantara', 'subdistrict' => 'Koja']);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Assessment;
use App\Models\AssessmentSchedule;
use App\Models\ScheduleQuotaRequest;
use App\Models\School;
use App\Models\User;
use App\Services\AskaSchoolDirectory;
use App\Services\SchoolFollowUpReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SchoolFollowUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_page_size_options_preserve_filters_and_pagination_and_reject_other_sizes(): void
    {
        Storage::fake('local');
        $this->saveDirectory(array_map(fn ($index) => [
            'source_id' => $index + 1, 'npsn' => (string) (20110000 + $index),
            'name' => 'SD TOA '.$index, 'jenjang' => 'SD', 'subdistrict' => 'KOJA',
        ], range(0, 119)));
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
        $url = route('admin.school-follow-up.index');
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('filters.per_page', 25)->where('schools.per_page', 25)->has('schools.data', 25));
        foreach ([25, 50, 100] as $size) {
            $this->get($url.'?per_page='.$size.'&search=SD&subdistrict=KOJA')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('filters.per_page', $size)
                    ->where('schools.per_page', $size)->where('schools.total', 120)->has('schools.data', $size)
                    ->where('schools.next_page_url', fn ($value) => str_contains($value, 'per_page='.$size)
                        && str_contains($value, 'search=SD') && str_contains($value, 'subdistrict=KOJA')));
        }
        $this->get($url.'?per_page=50&page=2')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('schools.current_page', 2)->where('schools.from', 51)->where('schools.to', 100)
            ->has('schools.data', 50));
        foreach ([0, 20, 101, 'invalid'] as $size) {
            $this->get($url.'?per_page='.$size)->assertRedirect()->assertSessionHasErrors('per_page');
        }
    }

    public function test_missing_snapshot_does_not_emit_php_deprecations(): void
    {
        Storage::fake('local');
        $deprecations = [];
        set_error_handler(function (int $severity, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);
        try {
            $snapshot = app(AskaSchoolDirectory::class)->snapshot();
        } finally {
            restore_error_handler();
        }
        $this->assertFalse($snapshot['available']);
        $this->assertSame([], $deprecations);
    }

    private function saveDirectory(array $schools): void
    {
        Storage::disk('local')->put('school-directory/aska-sd.json', json_encode([
            'source' => config('aska.school_directory_url'), 'synced_at' => now()->toIso8601String(), 'schools' => $schools,
        ]));
    }

    private function scenario(): array
    {
        Storage::fake('local');
        Http::preventStrayRequests();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $packs = collect(['Matematika', 'Bahasa Indonesia'])->map(fn ($name) => Assessment::create([
            'title' => 'Paket '.$name, 'created_by' => $admin->id, 'grade_level' => 6, 'duration_minutes' => 60,
            'status' => 'published', 'settings' => ['type' => 'together'],
        ]));
        $sources = [];
        $schools = [];
        foreach (['Belum Daftar', 'Tanpa Operator', 'Tanpa Siswa', 'Tanpa Sesi', 'Sebagian', 'Lengkap'] as $index => $name) {
            $npsn = '2010010'.$index;
            $sources[] = ['source_id' => $index + 1, 'npsn' => $npsn, 'name' => 'SD '.$name, 'jenjang' => 'SD', 'ownership' => $index % 2 ? 'swasta' : 'negeri', 'subdistrict' => $index % 2 ? 'KOJA' : 'CILINCING'];
            if ($index === 0) {
                continue;
            }
            $school = School::create(['name' => 'SD '.$name, 'npsn' => $npsn]);
            $schools[$index] = $school;
            if ($index > 1) {
                User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Operator]);
            }
            if ($index > 2) {
                User::factory()->count(3)->create(['school_id' => $school->id, 'role' => UserRole::Student, 'grade_level' => 6, 'is_active' => true]);
            }
            if ($index >= 4) {
                foreach ($packs as $packIndex => $pack) {
                    AssessmentSchedule::create([
                        'assessment_id' => $pack->id, 'school_npsn' => $npsn, 'scheduled_date' => today()->subDay(),
                        'session_number' => $packIndex + 1, 'student_count' => $index === 4 ? ($packIndex === 0 ? 5 : 1) : 3,
                        'starts_at' => now()->subDay(), 'ends_at' => now()->subDay()->addHour(), 'created_by' => $admin->id,
                    ]);
                }
            }
        }
        // Non-active, other-grade and soft-deleted users must not inflate the primary quota.
        User::factory()->create(['school_id' => $schools[4]->id, 'role' => UserRole::Student, 'grade_level' => 6, 'is_active' => false]);
        User::factory()->create(['school_id' => $schools[4]->id, 'role' => UserRole::Student, 'grade_level' => 9, 'is_active' => true]);
        $deleted = User::factory()->create(['school_id' => $schools[4]->id, 'role' => UserRole::Student, 'grade_level' => 6, 'is_active' => true]);
        $deleted->delete();
        ScheduleQuotaRequest::create([
            'assessment_id' => $packs[0]->id, 'school_id' => $schools[4]->id, 'requested_by' => $admin->id,
            'requested_count' => 20, 'reason' => 'Tambahan TOA', 'status' => 'approved', 'approved_count' => 20,
        ]);
        $this->saveDirectory($sources);

        return [$admin, $packs, $sources, $schools];
    }

    public function test_report_matches_reference_stages_and_keeps_package_shortfalls_separate(): void
    {
        [$admin, $packs, $sources, $schools] = $this->scenario();
        $rows = app(SchoolFollowUpReport::class)->rows($sources, $packs);
        $this->assertSame(['not_registered', 'not_registered', 'no_students', 'no_sessions', 'partial', 'complete'], $rows->pluck('status')->all());
        $partial = $rows->firstWhere('npsn', $schools[4]->npsn);
        $this->assertSame('Masuk TOA melalui akun operator pada ASKA Portal', $rows->first()['action']);
        $this->assertSame(3, $partial['primary_quota']);
        $this->assertSame(5, $partial['students_count']);
        $this->assertSame(2, $partial['session_count']);
        $this->assertSame(2, $partial['missing']);
        $this->assertSame(20, $partial['quotas'][0]['additional']);
        $this->assertSame([0, 2], array_column($partial['quotas'], 'missing'));
        $this->actingAs($admin)->get(route('admin.school-follow-up.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('schools.data', 6)->where('stats.not_registered', 2)->where('stats.follow_up', 5)
            ->where('stats.missing', 8)->where('stats.complete', 1)->has('selectedAssessments', 2));
        Http::assertNothingSent();
    }

    public function test_filters_scope_package_quota_and_keep_status_card_totals_independent(): void
    {
        [$admin, $packs, , $schools] = $this->scenario();
        $this->actingAs($admin)->get(route('admin.school-follow-up.index', ['status' => 'partial']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('schools.data', 1)
            ->where('stats.not_registered', 2)->where('schools.data.0.npsn', $schools[4]->npsn));
        $this->get(route('admin.school-follow-up.index', ['search' => $schools[4]->npsn, 'assessment_ids' => [$packs[0]->id]]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('schools.data', 1)
            ->where('schools.data.0.status', 'complete')->where('schools.data.0.missing', 0)->has('selectedAssessments', 1));
        $this->get(route('admin.school-follow-up.index', ['subdistrict' => 'KOJA']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('stats.total', 3));
        $this->get(route('admin.school-follow-up.index', ['assessment_ids' => [99999]]))->assertStatus(422);
    }

    public function test_ownership_filter_defaults_to_all_and_updates_rows_cards_and_pagination(): void
    {
        [$admin] = $this->scenario();
        $this->actingAs($admin)->get(route('admin.school-follow-up.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.school_type', 'all')->where('schools.total', 6));
        $this->get(route('admin.school-follow-up.index', ['school_type' => 'negeri']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('filters.school_type', 'negeri')
                ->where('stats.total', 3)->where('stats.complete', 0)->where('schools.total', 3)
                ->where('schools.data', fn ($rows) => collect($rows)->every(fn ($row) => $row['ownership'] === 'negeri')));
        $this->get(route('admin.school-follow-up.index', ['school_type' => 'swasta']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('stats.total', 3)->where('stats.complete', 1)
                ->where('schools.data', fn ($rows) => collect($rows)->every(fn ($row) => $row['ownership'] === 'swasta')));
        $this->get(route('admin.school-follow-up.index', ['school_type' => 'all']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('schools.total', 6));
    }

    public function test_ownership_comes_from_portal_data_and_survives_autocomplete_refresh_without_status(): void
    {
        Storage::fake('local');
        $this->saveDirectory([['source_id' => 1, 'npsn' => '20100001', 'name' => 'SD TOA', 'subdistrict' => 'KOJA', 'jenjang' => 'SD']]);
        $directory = app(AskaSchoolDirectory::class);
        $this->assertSame(1, $directory->importOwnership([['npsn' => '20100001', 'status' => 'NEGERI']]));
        $this->assertSame('negeri', $directory->snapshot()['schools'][0]['ownership']);
        Http::fake(function ($request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response($query['q'] === '2__' ? [['id' => 1, 'npsn' => '20100001', 'name' => 'SD TOA', 'jenjang' => 'SD', 'kecamatan' => 'KOJA']] : []);
        });
        $directory->sync();
        $this->assertSame('negeri', $directory->snapshot()['schools'][0]['ownership']);
        $this->assertDatabaseCount('schools', 0);
    }

    public function test_sub_admin_reads_analysis_without_writes_but_cannot_refresh_and_operator_is_denied(): void
    {
        $this->scenario();
        $before = Storage::disk('local')->get('school-directory/aska-sd.json');
        $this->actingAs(User::factory()->create(['role' => UserRole::SubAdmin]))->get(route('admin.school-follow-up.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('canSync', false)->has('schools.data', 6));
        $this->assertSame($before, Storage::disk('local')->get('school-directory/aska-sd.json'));
        $this->assertDatabaseCount('audit_logs', 0);
        $this->post(route('admin.school-follow-up.sync'))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::Operator]))->get(route('admin.school-follow-up.index'))->assertForbidden();
    }

    public function test_missing_directory_is_unknown_instead_of_claiming_schools_are_registered(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->get(route('admin.school-follow-up.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('directory.available', false)->has('schools.data', 0)
            ->where('schools.links.0.label', '&laquo; Sebelumnya'));
    }

    public function test_complete_sd_directory_is_read_beyond_autocomplete_limit_and_demo_is_excluded(): void
    {
        Storage::fake('local');
        $rows = [];
        for ($i = 0; $i < 11; $i++) {
            $rows[] = ['id' => $i + 1, 'npsn' => (string) (20100000 + $i), 'name' => 'SD TOA '.$i, 'jenjang' => $i === 9 ? 'SMP' : 'SD', 'kecamatan' => 'KOJA'];
        }
        $rows[] = ['id' => 99, 'npsn' => '99999999', 'name' => 'SD DATA UJI', 'jenjang' => 'SD', 'kecamatan' => 'KOJA'];
        Http::fake(function ($request) use ($rows) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            $prefix = rtrim($query['q'], '_');

            return Http::response(array_slice(array_values(array_filter($rows, fn ($row) => str_starts_with($row['npsn'], $prefix))), 0, 10));
        });
        $snapshot = app(AskaSchoolDirectory::class)->sync();
        $this->assertCount(10, $snapshot['schools']);
        $this->assertContains('20100010', array_column($snapshot['schools'], 'npsn'));
        $this->assertNotContains('20100009', array_column($snapshot['schools'], 'npsn'));
        $this->assertNotContains('99999999', array_column($snapshot['schools'], 'npsn'));
        $this->assertGreaterThan(10, $snapshot['request_count']);
        $this->assertDatabaseCount('schools', 0);
        $this->assertTrue(app(AskaSchoolDirectory::class)->snapshot()['available']);
    }

    public function test_directory_retries_a_temporary_source_failure_before_saving_complete_data(): void
    {
        Storage::fake('local');
        $calls = 0;
        Http::fake(function ($request) use (&$calls) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            if ($query['q'] !== '2__') {
                return Http::response([]);
            }
            if (++$calls === 1) {
                return Http::response([], 503);
            }

            return Http::response([['id' => 1, 'npsn' => '20100001', 'name' => 'SD TOA', 'jenjang' => 'SD', 'kecamatan' => 'KOJA']]);
        });

        $snapshot = app(AskaSchoolDirectory::class)->sync();
        $this->assertSame(2, $calls);
        $this->assertCount(1, $snapshot['schools']);
        $this->assertTrue(app(AskaSchoolDirectory::class)->snapshot()['available']);
    }

    public function test_verified_paud_records_are_excluded_even_when_aska_labels_them_sd_in_cached_data(): void
    {
        Storage::fake('local');
        $this->assertSame('KB', config('aska.education_level_corrections.69857208.level'));
        $sources = [['source_id' => 1, 'npsn' => '20100001', 'name' => 'SD TOA', 'subdistrict' => 'KOJA', 'jenjang' => 'SD']];
        foreach (config('aska.education_level_corrections') as $npsn => $correction) {
            $sources[] = ['source_id' => count($sources) + 1, 'npsn' => (string) $npsn, 'name' => $correction['name'], 'jenjang' => 'SD', 'subdistrict' => 'KOJA'];
        }
        $this->saveDirectory($sources);
        $directory = app(AskaSchoolDirectory::class);
        $this->assertSame(['20100001'], array_column($directory->snapshot()['schools'], 'npsn'));
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->get(route('admin.school-follow-up.index'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('schools.total', 1)
            ->where('directory.school_count', 1)->has('directory.education_level_corrections', 4));
    }

    public function test_failed_refresh_preserves_complete_previous_directory(): void
    {
        Storage::fake('local');
        $this->saveDirectory([['source_id' => 1, 'npsn' => '20100001', 'name' => 'SD TOA', 'subdistrict' => 'KOJA', 'jenjang' => 'SD']]);
        $before = Storage::disk('local')->get('school-directory/aska-sd.json');
        Http::fake(['*' => Http::response([], 503)]);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->post(route('admin.school-follow-up.sync'))
            ->assertRedirect()->assertSessionHas('error');
        $this->assertSame($before, Storage::disk('local')->get('school-directory/aska-sd.json'));
        $this->assertDatabaseCount('audit_logs', 0);
    }
}

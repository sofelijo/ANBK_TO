<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class SchoolStudentManagementTest extends TestCase
{
    use RefreshDatabase;

    private function operator(string $level = 'SD'): array
    {
        $school = School::create(['name' => 'Sekolah TOA '.$level, 'npsn' => '12345678', 'settings' => ['admin_profile' => ['jenjang' => $level]]]);
        $operator = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Operator, 'is_active' => true, 'approved_at' => now()]);

        return [$school, $operator];
    }

    private function upload(array $rows, ?int $lastRow = null, bool $legacyOrder = false): UploadedFile
    {
        $workbook = IOFactory::load(resource_path('templates/template-siswa-toa.xlsx'));
        $sheet = $workbook->getSheetByName('Siswa');
        if ($legacyOrder) {
            $sheet->fromArray([['nama', 'nisn', 'password']], null, 'B5');
        }
        foreach ($rows as $offset => $values) {
            foreach ($values as $index => $value) {
                $type = is_string($value) && str_starts_with($value, '=') ? DataType::TYPE_FORMULA : DataType::TYPE_STRING;
                $sheet->setCellValueExplicit([$index + 2, $offset + 6], $value, $type);
            }
        }
        if ($lastRow !== null) {
            $sheet->setCellValue('B'.$lastRow, 'Data terlalu jauh');
        }
        $path = tempnam(sys_get_temp_dir(), 'toa-students-');
        try {
            (new Xlsx($workbook))->save($path);

            return UploadedFile::fake()->createWithContent('siswa.xlsx', file_get_contents($path));
        } finally {
            $workbook->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_manual_creation_uses_operator_school_and_automatic_grade_and_requires_password_at_login(): void
    {
        [$school, $operator] = $this->operator();
        $other = School::create(['name' => 'SMP TOA', 'npsn' => '87654321', 'settings' => ['admin_profile' => ['jenjang' => 'SMP']]]);
        $this->actingAs($operator)->post(route('school.students.store'), [
            'name' => 'Siswa Baru', 'nisn' => '0012345678', 'password' => 'belajar6',
            'school_id' => $other->id, 'role' => 'admin', 'grade_level' => 12,
        ])->assertRedirect(route('school.students.index'))->assertSessionHasNoErrors();
        $student = User::where('student_identifier', '0012345678')->sole();
        $this->assertSame($school->id, $student->school_id);
        $this->assertSame(6, $student->grade_level);
        $this->assertSame(UserRole::Student, $student->role);
        $this->assertTrue($student->is_active);
        $this->assertTrue($student->student_password_required);
        $this->assertSame($operator->id, $student->approved_by);
        $this->assertTrue(Hash::check('belajar6', $student->password));
        $this->assertNotSame('belajar6', $student->password);
        $this->post(route('logout'));
        $credentials = ['nisn' => '0012345678'];
        $this->post(route('student-login'), $credentials)->assertSessionHasErrors('password');
        $this->post(route('student-login'), [...$credentials, 'password' => 'salah123'])->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->post(route('student-login'), [...$credentials, 'password' => 'belajar6'])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($student);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $student->id, 'action' => 'student.logged_in_with_password']);
    }

    public function test_duplicates_do_not_change_existing_student_or_password(): void
    {
        [$school, $operator] = $this->operator();
        $student = User::factory()->create(['school_id' => $school->id, 'role' => UserRole::Student, 'name' => 'Nama Lama', 'student_identifier' => '0012345678', 'is_active' => false, 'approved_at' => null]);
        $password = $student->password;
        $this->actingAs($operator)->post(route('school.students.store'), ['name' => 'Nama Baru', 'nisn' => '0012345678', 'password' => 'diganti123'])->assertSessionHasErrors('nisn');
        $this->assertSame('Nama Lama', $student->fresh()->name);
        $this->assertSame($password, $student->fresh()->password);
        $this->assertFalse($student->fresh()->is_active);
        $this->assertNull($student->fresh()->approved_at);
    }

    public function test_manual_creation_rejects_invalid_nisn_and_short_or_missing_password(): void
    {
        [, $operator] = $this->operator();
        $this->actingAs($operator)->post(route('school.students.store'), ['name' => 'Siswa', 'nisn' => '123', 'password' => '123'])->assertSessionHasErrors(['nisn', 'password']);
        $this->post(route('school.students.store'), ['name' => 'Siswa', 'nisn' => '0012345678'])->assertSessionHasErrors('password');
        $this->assertSame(0, User::where('role', UserRole::Student)->count());
    }

    public function test_manual_creation_and_import_reject_nisn_registered_at_another_school(): void
    {
        [, $operator] = $this->operator();
        $other = School::create(['name' => 'SD TOA Lain', 'npsn' => '87654321']);
        $student = User::factory()->create([
            'school_id' => $other->id, 'role' => UserRole::Student,
            'student_identifier' => '0012345678',
        ]);
        $this->actingAs($operator)->post(route('school.students.store'), [
            'name' => 'Nama Baru', 'nisn' => '0012345678', 'password' => 'belajar6',
        ])->assertSessionHasErrors('nisn');
        $this->post(route('school.students.import'), [
            'file' => $this->upload([['0012345678', 'Nama Baru', 'belajar6']]),
        ])->assertSessionHas('student_import_result', fn (array $result): bool => $result['imported'] === 0 && count($result['errors']) === 1);
        $this->assertSame($other->id, $student->fresh()->school_id);
        $this->assertSame(1, User::where('student_identifier', '0012345678')->count());
    }

    public function test_admin_must_choose_school_and_grade_is_derived_from_its_profile(): void
    {
        [$school] = $this->operator('SMK');
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true, 'approved_at' => now()]);
        $payload = ['name' => 'Siswa SMK', 'nisn' => '0012345678', 'password' => 'belajar12'];
        $this->actingAs($admin)->post(route('school.students.store'), $payload)->assertSessionHasErrors('school_id');
        $this->post(route('school.students.store'), [...$payload, 'school_id' => $school->id])->assertSessionHasNoErrors();
        $this->assertSame(12, User::where('student_identifier', $payload['nisn'])->sole()->grade_level);
    }

    public function test_unknown_school_level_is_not_guessed(): void
    {
        [$school, $operator] = $this->operator('TK');
        $this->actingAs($operator)->post(route('school.students.store'), ['name' => 'Siswa', 'nisn' => '0012345678', 'password' => 'belajar6'])->assertSessionHasErrors('school_id');
        $this->assertNull($school->studentGradeLevel());
        $this->assertSame(0, User::where('role', UserRole::Student)->count());
    }

    public function test_template_places_nisn_before_name_and_password_and_keeps_identifiers_as_text(): void
    {
        [, $operator] = $this->operator();
        $this->actingAs($operator)->get(route('school.students.index'))
            ->assertInertia(fn (Assert $page) => $page->where('studentTemplateUrl', route('school.students.template', [
                'v' => substr(hash_file('sha256', resource_path('templates/template-siswa-toa.xlsx')), 0, 12),
            ])));
        $response = $this->get(route('school.students.template'))->assertOk()->assertDownload('template-siswa-toa.xlsx');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('Pragma', 'no-cache')->assertHeader('Expires', '0');
        $workbook = IOFactory::load(resource_path('templates/template-siswa-toa.xlsx'));
        $sheet = $workbook->getSheetByName('Siswa');
        $this->assertSame([['nisn', 'nama', 'password']], $sheet->rangeToArray('B5:D5'));
        $this->assertSame('@', $sheet->getStyle('B6')->getNumberFormat()->getFormatCode());
        $this->assertSame('@', $sheet->getStyle('D6')->getNumberFormat()->getFormatCode());
        $workbook->disconnectWorksheets();
    }

    public function test_excel_import_preserves_zeroes_reports_each_bad_row_and_does_not_overwrite_duplicates(): void
    {
        [$school, $operator] = $this->operator('SMP');
        $rows = [
            ['0012345678', 'Siswa A', 'belajar9'],
            ['0012345679', 'Siswa B', '000123'],
            ['0012345678', 'Duplikat', 'diganti'],
            ['12345', 'NISN Salah', 'belajar9'],
            ['0012345680', 'Password Pendek', '123'],
            ['0012345681', 'Rumus', '=1+1'],
        ];
        $this->actingAs($operator)->post(route('school.students.import'), ['file' => $this->upload($rows), 'school_id' => 999])
            ->assertSessionHasNoErrors()->assertSessionHas('student_import_result', fn (array $result): bool => $result['imported'] === 2 && array_column($result['errors'], 'row') === [8, 9, 10, 11]);
        $students = User::where('role', UserRole::Student)->orderBy('student_identifier')->get();
        $this->assertCount(2, $students);
        $this->assertSame('Siswa A', $students[0]->name);
        $this->assertTrue(Hash::check('belajar9', $students[0]->password));
        $this->assertTrue(Hash::check('000123', $students[1]->password));
        foreach ($students as $student) {
            $this->assertSame($school->id, $student->school_id);
            $this->assertSame(9, $student->grade_level);
            $this->assertTrue($student->is_active);
            $this->assertTrue($student->student_password_required);
        }
        $this->post(route('school.students.import'), ['file' => $this->upload(array_slice($rows, 0, 2))])
            ->assertSessionHas('student_import_result', fn (array $result): bool => $result['imported'] === 0 && count($result['errors']) === 2);
        $this->assertSame(2, User::where('role', UserRole::Student)->count());
    }

    public function test_excel_import_still_accepts_legacy_name_before_nisn_columns(): void
    {
        [$school, $operator] = $this->operator();
        $this->actingAs($operator)->post(route('school.students.import'), [
            'file' => $this->upload([['Siswa Lama', '0012345678', 'belajar6']], legacyOrder: true),
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('student_import_result', fn (array $result): bool => $result['imported'] === 1 && $result['errors'] === []);
        $this->assertDatabaseHas('users', [
            'school_id' => $school->id, 'name' => 'Siswa Lama', 'student_identifier' => '0012345678',
        ]);
    }

    public function test_empty_or_oversized_workbook_does_not_create_any_students(): void
    {
        [, $operator] = $this->operator();
        $this->actingAs($operator)->post(route('school.students.import'), ['file' => $this->upload([])])->assertSessionHasErrors('file');
        $this->post(route('school.students.import'), ['file' => $this->upload([['0012345678', 'Siswa', 'belajar6']], 1006)])->assertSessionHasErrors('file');
        $this->assertSame(0, User::where('role', UserRole::Student)->count());
    }

    public function test_teacher_and_student_cannot_create_or_import_school_accounts(): void
    {
        [$school] = $this->operator();
        foreach ([UserRole::Teacher, UserRole::Student] as $role) {
            $user = User::factory()->create(['school_id' => $school->id, 'role' => $role, 'is_active' => true, 'approved_at' => now()]);
            $this->actingAs($user)->post(route('school.students.store'), [])->assertForbidden();
            $this->post(route('school.students.import'), [])->assertForbidden();
            $this->get(route('school.students.template'))->assertForbidden();
        }
    }
}

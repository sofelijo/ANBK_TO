<?php

namespace Database\Seeders;

use App\Enums\AiGenerationStatus;
use App\Enums\AiGenerationType;
use App\Enums\AssessmentStatus;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Enums\UserRole;
use App\Models\AiGeneration;
use App\Models\Assessment;
use App\Models\Competency;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use App\Services\QuestionSnapshotService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class MobileTryOutDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Demo mobile hanya boleh dibuat pada lingkungan lokal.');
        }

        DB::transaction(function (): void {
            $school = School::firstOrCreate(['npsn' => '31999992'], [
                'name' => 'SD TOA Demo Mobile', 'subdistrict' => 'Koja', 'timezone' => 'Asia/Jakarta',
            ]);
            $teacher = User::firstOrCreate(['email' => 'guru.demo.mobile@toa.local'], [
                'school_id' => $school->id, 'name' => 'Guru Demo Mobile TOA',
                'password' => 'ToaMobile2026!', 'role' => UserRole::Teacher,
                'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(),
            ]);
            foreach (range(1, 10) as $number) {
                $nisn = sprintf('99000020%02d', $number);
                $email = "siswa.demo.mobile.{$number}@toa.local";
                if (User::where('student_identifier', $nisn)->where('email', '!=', $email)->exists()) {
                    throw new RuntimeException("NISN demo {$nisn} sudah digunakan akun lain.");
                }
                User::firstOrCreate(['email' => $email], [
                    'school_id' => $school->id, 'name' => sprintf('Siswa Demo Mobile TOA %02d', $number),
                    'password' => 'ToaMobile2026!', 'role' => UserRole::Student,
                    'student_identifier' => $nisn, 'student_password_required' => true,
                    'grade_level' => 6, 'is_active' => true, 'approved_at' => now(), 'email_verified_at' => now(),
                ]);
            }

            $competencies = [];
            foreach (['BIND' => 'Bahasa Indonesia', 'MAT' => 'Matematika'] as $code => $name) {
                $subject = Subject::firstOrCreate(['school_id' => $school->id, 'code' => "{$code}-DEMO-MOBILE"], [
                    'name' => $name, 'ai_question_format' => $code === 'BIND' ? 'story' : 'direct',
                ]);
                $competencies[$code] = Competency::firstOrCreate(['school_id' => $school->id, 'code' => "{$code}6-DEMO-MOBILE"], [
                    'subject_id' => $subject->id, 'name' => $code === 'BIND' ? 'Memahami bacaan' : 'Bilangan, pengukuran, dan data',
                    'domain' => $code === 'BIND' ? 'Literasi' : 'Numerasi', 'grade_level' => 6,
                ]);
            }

            // A fresh package allows another trial without changing earlier attempts.
            $assessment = Assessment::create([
                'created_by' => $teacher->id, 'subject_id' => null,
                'title' => 'TOA Demo Mobile · 2 Bundel Indonesia + 6 Matematika · '.now()->format('d/m H:i'),
                'description' => 'Demo kelas 6: dua bacaan Bahasa Indonesia (masing-masing tiga soal) dan enam soal Matematika. Coba pilihan tunggal, pilihan ganda kompleks, isian, menjodohkan, dan matriks.',
                'grade_level' => 6, 'duration_minutes' => 30, 'status' => AssessmentStatus::Published,
                'starts_at' => now()->subMinute(), 'ends_at' => now()->addWeek(),
                'settings' => ['type' => Assessment::TYPE_REGULAR, 'selection_mode' => 'manual',
                    'question_count' => 12, 'shuffle_questions' => false, 'shuffle_options' => false,
                    'show_navigation' => true, 'require_all_answers' => true],
                'competency_slots' => array_values(array_map(fn (Competency $item) => $item->id, $competencies)),
            ]);

            $position = 0;
            foreach ($this->bundles() as $bundle) {
                $generation = AiGeneration::create([
                    'school_id' => $school->id, 'requested_by' => $teacher->id, 'assessment_id' => $assessment->id,
                    'type' => AiGenerationType::StoryQuestions, 'status' => AiGenerationStatus::Completed,
                    'provider' => 'seeder', 'model' => 'static', 'input_hash' => hash('sha256', (string) Str::uuid()),
                    'request_payload' => ['source' => 'seeder', 'format' => 'story', 'theme' => $bundle['title'],
                        'subject_id' => $competencies['BIND']->subject_id, 'competency_id' => $competencies['BIND']->id,
                        'question_count' => 3, 'submission_mode' => 'review', 'draft_complete' => true],
                ]);
                $questionIds = [];
                foreach ($bundle['questions'] as $specification) {
                    $question = $this->question($teacher, $competencies['BIND'], $specification, [
                        'story_generation_id' => $generation->id, 'stimulus' => $bundle['text'],
                        'metadata' => ['story_generation_id' => $generation->id, 'generation_format' => 'story'],
                    ]);
                    $questionIds[] = $question->id;
                    $assessment->questions()->attach($question->id, ['position' => ++$position, 'points' => 1]);
                }
                $generation->update(['result_payload' => ['source' => 'seeder', 'format' => 'story',
                    'title' => $bundle['title'], 'story' => $bundle['text'], 'question_count' => 3, 'question_ids' => $questionIds]]);
            }
            foreach ($this->mathQuestions() as $specification) {
                $question = $this->question($teacher, $competencies['MAT'], $specification);
                $assessment->questions()->attach($question->id, ['position' => ++$position, 'points' => 1]);
            }
            app(QuestionSnapshotService::class)->snapshotAssessment($assessment);
            $this->command?->info("Demo mobile siap: paket {$assessment->id}, 12 soal, tersedia sampai {$assessment->ends_at->format('d/m/Y H:i')} WIB.");
        });
    }

    private function question(User $teacher, Competency $competency, array $specification, array $extra = []): Question
    {
        $question = Question::create([
            'author_id' => $teacher->id, 'competency_id' => $competency->id,
            'type' => $specification['type'] ?? QuestionType::SingleChoice, 'status' => QuestionStatus::Published,
            'title' => $specification['title'], 'prompt' => $specification['prompt'],
            'explanation' => $specification['explanation'], 'metadata' => $specification['metadata'] ?? [],
            'difficulty' => 2, 'grade_level' => 6, 'approved_by' => $teacher->id, 'approved_at' => now(),
            ...$extra,
        ]);
        foreach ($specification['options'] ?? [] as $index => [$content, $correct]) {
            $question->options()->create(['label' => chr(65 + $index), 'content' => $content,
                'is_correct' => $correct, 'position' => $index + 1]);
        }

        return $question;
    }

    private function bundles(): array
    {
        return [
            ['title' => 'Taman Baca di Ujung Gang',
                'text' => "Taman Baca di Ujung Gang\n\nSetiap Sabtu sore, Nara dan teman-temannya berkumpul di teras rumah Pak Danu. Di sana terdapat dua rak buku sumbangan warga. Anak-anak boleh membaca di tempat atau meminjam satu buku selama seminggu.\n\nSuatu hari, hujan deras membuat beberapa buku di rak bawah basah. Nara mengusulkan agar rak dipindahkan menjauhi tepi teras. Ia juga mengajak teman-temannya membuat sampul pelindung dari bahan bekas yang masih bersih. Pak Danu menyetujui usul itu.\n\nSejak saat itu, mereka bergiliran merapikan rak sebelum pulang. Nara senang karena buku-buku tetap terawat dan semakin banyak anak datang membaca.",
                'questions' => [
                    ['title' => 'Waktu kegiatan taman baca', 'prompt' => 'Kapan Nara dan teman-temannya berkumpul di taman baca?',
                        'options' => [['Setiap Senin pagi', false], ['Setiap Sabtu sore', true], ['Setiap Minggu malam', false], ['Setiap hari sebelum sekolah', false]],
                        'explanation' => 'Paragraf pertama menyebutkan kegiatan berlangsung setiap Sabtu sore.'],
                    ['title' => 'Alasan rak dipindahkan', 'prompt' => 'Mengapa Nara mengusulkan rak dipindahkan menjauhi tepi teras?',
                        'options' => [['Agar buku tidak terkena air hujan', true], ['Agar buku tidak boleh dipinjam', false], ['Karena teras akan dijual', false], ['Karena semua buku sudah rusak', false]],
                        'explanation' => 'Beberapa buku basah ketika hujan deras. Memindahkan rak membantu melindungi buku dari air hujan.'],
                    ['title' => 'Sikap tokoh Nara', 'prompt' => 'Sikap apa yang ditunjukkan Nara melalui tindakannya?',
                        'options' => [['Acuh terhadap barang bersama', false], ['Ingin bekerja sendirian', false], ['Peduli dan mampu mengajak bekerja sama', true], ['Takut menyampaikan pendapat', false]],
                        'explanation' => 'Nara peduli terhadap buku dan mengajak teman-temannya membuat pelindung serta merawat taman baca.'],
                ]],
            ['title' => 'Bank Sampah Sekolah',
                'text' => "Bank Sampah Sekolah\n\nSD Pelita membuka bank sampah setiap Jumat pagi. Siswa membawa botol plastik dan kertas bekas yang sudah dipisahkan. Botol harus dikosongkan dan dibersihkan agar tidak menimbulkan bau. Petugas menimbang sampah lalu mencatat beratnya pada buku tabungan kelas.\n\nPada bulan pertama, kelas 6 mengumpulkan 24 kilogram kertas bekas. Hasil penjualannya digunakan untuk membeli bibit cabai. Bibit ditanam di kebun sekolah dan dirawat bergiliran.\n\nProgram ini mengajarkan bahwa sampah yang dipilah masih memiliki manfaat. Namun, sekolah tetap mengutamakan pengurangan sampah. Siswa dianjurkan membawa botol minum dan kotak makan yang dapat digunakan kembali.",
                'questions' => [
                    ['title' => 'Informasi hasil bank sampah', 'prompt' => 'Untuk apa hasil penjualan kertas bekas kelas 6 digunakan?',
                        'options' => [['Membeli buku tabungan baru', false], ['Membayar petugas kebersihan', false], ['Membeli botol plastik', false], ['Membeli bibit cabai', true]],
                        'explanation' => 'Paragraf kedua menyatakan hasil penjualan digunakan untuk membeli bibit cabai.'],
                    ['title' => 'Tujuan membersihkan botol', 'prompt' => 'Apa tujuan botol dikosongkan dan dibersihkan sebelum diserahkan?',
                        'options' => [['Agar beratnya bertambah', false], ['Agar tidak menimbulkan bau', true], ['Agar tidak dapat dipakai lagi', false], ['Agar berubah menjadi kertas', false]],
                        'explanation' => 'Tujuan membersihkan botol disebutkan secara langsung pada paragraf pertama, yaitu agar tidak menimbulkan bau.'],
                    ['title' => 'Pesan program bank sampah', 'prompt' => 'Simpulan apa yang paling sesuai dengan bacaan?',
                        'options' => [['Semua sampah harus disimpan di kelas', false], ['Siswa sebaiknya membeli lebih banyak botol plastik', false], ['Pemilahan bermanfaat, tetapi pengurangan sampah tetap diutamakan', true], ['Hanya kelas 6 yang boleh memilah sampah', false]],
                        'explanation' => 'Paragraf terakhir menghubungkan manfaat pemilahan dengan pentingnya mengurangi sampah melalui wadah yang digunakan kembali.'],
                ]],
        ];
    }

    private function mathQuestions(): array
    {
        return [
            ['title' => 'Pecahan kue', 'prompt' => 'Ibu memiliki 3/4 bagian kue. Sebanyak 1/4 bagian kue diberikan kepada tetangga. Berapa bagian kue yang tersisa?',
                'options' => [['1/4', false], ['1/2', true], ['2/3', false], ['1', false]],
                'explanation' => '3/4 − 1/4 = 2/4 = 1/2 bagian kue.'],
            ['title' => 'Luas kebun', 'prompt' => 'Kebun berbentuk persegi panjang memiliki panjang 12 meter dan lebar 8 meter. Berapa luas kebun tersebut?',
                'options' => [['20 meter persegi', false], ['40 meter persegi', false], ['96 meter persegi', true], ['192 meter persegi', false]],
                'explanation' => 'Luas persegi panjang = panjang × lebar = 12 × 8 = 96 meter persegi.'],
            ['type' => QuestionType::MultipleChoice, 'title' => 'Kelipatan enam', 'prompt' => 'Pilih SEMUA bilangan yang merupakan kelipatan 6.',
                'options' => [['12', true], ['18', true], ['20', false], ['30', true]],
                'explanation' => '12 = 6 × 2, 18 = 6 × 3, dan 30 = 6 × 5. Bilangan 20 bukan kelipatan 6.'],
            ['type' => QuestionType::ShortAnswer, 'title' => 'Rata-rata jumlah buku', 'prompt' => 'Jumlah buku yang dipinjam selama tiga hari adalah 6, 8, dan 10 buku. Berapa rata-ratanya? Tuliskan angkanya saja.',
                'metadata' => ['accepted_answers' => ['8']],
                'explanation' => 'Rata-rata = (6 + 8 + 10) ÷ 3 = 24 ÷ 3 = 8 buku.'],
            ['type' => QuestionType::Matching, 'title' => 'Konversi satuan', 'prompt' => 'Pasangkan setiap ukuran di sebelah kiri dengan ukuran yang senilai di sebelah kanan.',
                'metadata' => ['matching_pairs' => [
                    ['left_id' => 'l1', 'left' => '1 meter', 'right_id' => 'r1', 'right' => '100 sentimeter'],
                    ['left_id' => 'l2', 'left' => '2 kilogram', 'right_id' => 'r2', 'right' => '2.000 gram'],
                    ['left_id' => 'l3', 'left' => '3 liter', 'right_id' => 'r3', 'right' => '3.000 mililiter'],
                ], 'matching_distractors' => [['id' => 'r4', 'content' => '10 sentimeter']]],
                'explanation' => '1 m = 100 cm; 2 kg = 2.000 g; dan 3 L = 3.000 mL.'],
            ['type' => QuestionType::CategoryMatrix, 'title' => 'Sifat bangun datar', 'prompt' => 'Tentukan Benar atau Salah untuk setiap pernyataan berikut.',
                'metadata' => ['answer_format' => 'true_false',
                    'matrix_columns' => [['id' => 'true', 'label' => 'Benar'], ['id' => 'false', 'label' => 'Salah']],
                    'matrix_rows' => [
                        ['id' => 'row1', 'statement' => 'Persegi mempunyai empat sisi sama panjang.', 'correct_column_id' => 'true'],
                        ['id' => 'row2', 'statement' => 'Segitiga mempunyai empat titik sudut.', 'correct_column_id' => 'false'],
                        ['id' => 'row3', 'statement' => 'Persegi panjang mempunyai empat sudut siku-siku.', 'correct_column_id' => 'true'],
                    ]],
                'explanation' => 'Persegi memiliki empat sisi sama panjang. Segitiga memiliki tiga titik sudut. Semua sudut persegi panjang adalah siku-siku.'],
        ];
    }
}

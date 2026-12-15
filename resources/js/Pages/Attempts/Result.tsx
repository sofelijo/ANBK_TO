import type { QuestionPdfResult } from '@/Lib/question-pdf';
import QuestionPdfButton from '@/Components/QuestionPdfButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import FormattedText from '@/Components/FormattedText';
import QuestionReviewCard, { type QuestionReview } from '@/Components/QuestionReviewCard';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { hasUnconfirmedBackup } from '@/Lib/AnswerQueue';

type Result = { id: number; percentage: number; correct_count: number; question_count: number; competency: { code: string; domain: string; name: string } };
type Recommendation = { id: number; reason: string; competency: { code: string; name: string }; question: { id: number; prompt: string; stimulus?: string } };
type Attempt = { started_at?: string | null; submitted_at?: string | null; duration_seconds?: number | null; public_id: string; score: number; max_score: number; summary: string; assessment: { title: string; duration_minutes?: number }; competency_results: Result[]; recommendations: Recommendation[] };

type ReviewRelease = { locked: boolean; release_at: string | null };
export default function ResultPage({ attempt, questionReviews, reviewRelease, preview = false, retryUrl, summaryOnly = false, detailsUrl, pdfResult }: { pdfResult?: QuestionPdfResult; attempt: Attempt; questionReviews: QuestionReview[]; reviewRelease?: ReviewRelease; preview?: boolean; retryUrl?: string; summaryOnly?: boolean; detailsUrl?: string }) {
    const [unsentBackup, setUnsentBackup] = useState<string | null>(null);
    useEffect(() => {
        if (summaryOnly || !reviewRelease?.locked || !reviewRelease.release_at) return;
        const release = new Date(reviewRelease.release_at).getTime();
        const timer = setInterval(() => {
            if (Date.now() >= release) {
                clearInterval(timer);
                router.reload({only:['attempt', 'questionReviews', 'reviewRelease']});
            }
        }, 15000);
        return () => clearInterval(timer);
    }, [summaryOnly, reviewRelease?.locked, reviewRelease?.release_at]);
    useEffect(() => {
        if (preview) return;
        try {
            const stored = window.localStorage.getItem(`toa-attempt-${attempt.public_id}`);
            if (hasUnconfirmedBackup(stored)) setUnsentBackup(stored);
        } catch { /* Browser storage may be unavailable. */ }
    }, [attempt.public_id, preview]);
    const downloadUnsentBackup = () => {
        const url = URL.createObjectURL(new Blob([unsentBackup ?? '{}'], { type: 'application/json' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = `toa-answers-${attempt.public_id}.json`;
        link.click();
        URL.revokeObjectURL(url);
    };
    const percentage = attempt.max_score > 0 ? Math.round((attempt.score / attempt.max_score) * 100) : 0;

    const formatTime = (value: string) => `${new Date(value).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', dateStyle: 'long', timeStyle: 'medium' })} WIB`;
    const formatDuration = (seconds: number) => `${Math.floor(seconds / 60)} menit${seconds % 60 ? ` ${seconds % 60} detik` : ''}`;
    const duration = attempt.duration_seconds == null ? null : Math.max(0, Math.floor(attempt.duration_seconds));

    const limitSeconds = attempt.assessment.duration_minutes == null ? null : attempt.assessment.duration_minutes * 60;
    const fasterSeconds = duration === null || limitSeconds === null ? null : Math.max(0, limitSeconds - duration);

    if (summaryOnly && !preview) return (
        <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Hasil Try Out</p><h1 className="mt-1 text-2xl font-bold text-slate-900">{attempt.assessment.title}</h1></div>}>
            <Head title="Nilai Try Out" />
            <div className="mx-auto max-w-xl space-y-5 px-4 py-10">
                {unsentBackup && <div role="alert" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"><p>Ada cadangan jawaban yang belum terkonfirmasi di browser. Nilai memakai jawaban di server. Simpan cadangan dan hubungi operator.</p><button type="button" onClick={downloadUnsentBackup} className="mt-2 font-semibold underline">Unduh cadangan jawaban</button></div>}
                <section className="rounded-2xl border border-emerald-200 bg-white p-8 text-center shadow-sm">
                    <p role="status" className="font-semibold text-emerald-700">Penilaian selesai</p>
                    <h2 className="mt-5 text-sm font-medium text-slate-500">Capaian</h2>
                    <p className="mt-2 text-5xl font-bold text-slate-900">{percentage}%</p>
                    <p className="mt-2 text-slate-600">{attempt.score} dari {attempt.max_score} poin</p>
                    <p className="mt-6 text-sm text-slate-600">Jawaban dan nilai sudah tersimpan. Kamu boleh menutup halaman ini dan kembali melihat hasilnya nanti.</p>
                    <p className="mt-3 text-xs text-slate-500">Rincian hasil dibuka saat diperlukan. Pembahasan mengikuti jadwal rilis paket.</p>
                    <div className="mt-6 flex flex-wrap justify-center gap-3">
                        {detailsUrl && <Link href={detailsUrl} className="rounded-lg bg-emerald-600 px-4 py-3 text-sm font-semibold text-white">Lihat rincian hasil</Link>}
                        <Link href={route('assessments.index')} className="rounded-lg border border-slate-300 px-4 py-3 text-sm font-semibold text-slate-700">Kembali ke daftar ujian</Link>
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );

    return (
        <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">{preview ? 'Hasil Coba Paket' : 'Hasil Try Out'}</p><h1 className="mt-1 text-2xl font-bold text-slate-900">{attempt.assessment.title}</h1></div>}>
            <Head title={preview ? 'Hasil Coba Paket' : 'Hasil Try Out'} />
            <div className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
                {unsentBackup && <div role="alert" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"><p>Ada cadangan jawaban di browser yang belum terkonfirmasi tersimpan saat ujian ditutup. Nilai ini memakai jawaban di server. Simpan cadangan dan hubungi operator untuk pemeriksaan; cadangan tidak otomatis mengubah nilai.</p><button type="button" onClick={downloadUnsentBackup} className="mt-2 font-semibold underline">Unduh cadangan jawaban</button></div>}
                {(attempt.started_at || attempt.submitted_at) && <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm" aria-labelledby="attempt-time-title">
                    <h2 id="attempt-time-title" className="text-lg font-semibold text-slate-900">Waktu pengerjaan</h2>
                    <dl className="mt-4 grid gap-4 text-sm sm:grid-cols-3">
                        <div><dt className="text-slate-500">Mulai</dt><dd className="mt-1 font-medium text-slate-900">{attempt.started_at ? <time dateTime={attempt.started_at}>{formatTime(attempt.started_at)}</time> : 'Tidak tercatat'}</dd></div>
                        <div><dt className="text-slate-500">Dikumpulkan</dt><dd className="mt-1 font-medium text-slate-900">{attempt.submitted_at ? <time dateTime={attempt.submitted_at}>{formatTime(attempt.submitted_at)}</time> : 'Tidak tercatat'}</dd></div>
                        <div><dt className="text-slate-500">Durasi pengerjaan</dt><dd className="mt-1 font-medium text-slate-900">{duration === null ? 'Tidak tercatat' : formatDuration(duration)}</dd></div>
                    </dl>
                    {limitSeconds !== null && <p className="mt-4 text-sm text-slate-500">Batas waktu paket: {attempt.assessment.duration_minutes} menit.</p>}
                    {fasterSeconds !== null && <p className="mt-2 text-sm font-semibold text-emerald-700">{fasterSeconds > 0 ? `Selesai ${formatDuration(fasterSeconds)} lebih cepat dari batas waktu.` : 'Selesai pada batas waktu paket.'}</p>}
                </section>}
                <section className="grid gap-5 rounded-2xl bg-slate-900 p-8 text-white md:grid-cols-[180px_minmax(0,1fr)] md:items-center">
                    <div>
                        <p className="text-sm text-slate-300">Capaian</p>
                        <p className="mt-1 text-5xl font-bold text-emerald-400">{percentage}%</p>
                        <p className="mt-2 text-sm text-slate-300">{attempt.score} dari {attempt.max_score} poin</p>
                        {!preview && <>
                        <button
                            type="button"
                            disabled
                            className="mt-5 w-full cursor-not-allowed rounded-xl border border-slate-600 bg-slate-800 px-4 py-3 text-sm font-bold text-slate-300"
                        >
                            Latihan dengan AI — Coming soon
                        </button>
                        <p className="mt-2 text-xs leading-5 text-slate-300">
                            Fitur latihan dengan AI akan segera hadir.
                        </p>
                        </>}
                    </div>
                    <div><h2 className="font-semibold">Ringkasan belajar</h2><p className="mt-2 leading-7 text-slate-300">{attempt.summary}</p></div>
                </section>

                {!reviewRelease?.locked && <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-lg font-semibold text-slate-900">Peta kompetensi</h2>
                    <div className="mt-5 space-y-5">
                        {attempt.competency_results.map((result) => (
                            <div key={result.id}>
                                <div className="flex justify-between gap-4 text-sm"><span className="font-medium text-slate-800">{result.competency.name}</span><span className="text-slate-500">{result.percentage}%</span></div>
                                <div className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100"><div className={`h-full rounded-full ${result.percentage < 50 ? 'bg-amber-500' : 'bg-emerald-500'}`} style={{ width: `${result.percentage}%` }} /></div>
                            </div>
                        ))}
                    </div>
                </section>}

                {reviewRelease?.locked ? <section className="rounded-2xl border border-amber-200 bg-amber-50 p-6" aria-labelledby="review-locked-title">
                    <div className="flex items-start gap-3">
                        <svg aria-hidden="true" className="mt-0.5 h-6 w-6 shrink-0 text-amber-800" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><rect x="5" y="10" width="14" height="11" rx="2" /><path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3" /></svg>
                        <div><h2 id="review-locked-title" className="text-lg font-semibold text-amber-900">Pembahasan belum dirilis</h2>
                            <p className="mt-2 text-sm leading-6 text-amber-900">Stimulus, soal, pilihan jawaban, kunci, dan pembahasan baru tersedia setelah jadwal rilis untuk seluruh paket.</p>
                            <p className="mt-3 text-sm font-semibold text-amber-900">{reviewRelease.release_at
                                ? `Dibuka pada ${new Date(reviewRelease.release_at).toLocaleString('id-ID', {timeZone:'Asia/Jakarta', dateStyle:'long', timeStyle:'short'})} WIB`
                                : 'Jadwal rilis menunggu penetapan pengelola.'}</p>
                        </div>
                    </div>
                </section> : <section>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-lg font-semibold text-slate-900">Pembahasan soal</h2>
                        {!preview && questionReviews.length > 0 && <QuestionPdfButton label="Download pembahasan (PDF)" load={async () => ({ title: attempt.assessment.title, questions: questionReviews, showAnswers: true, result: pdfResult })} />}
                    </div>
                    <p className="mt-1 text-sm text-slate-500">Pilihanmu yang salah ditandai merah. Jawaban benar ditandai hijau. Urutan soal dan pilihan sama seperti saat ujian.</p>
                    <div className="mt-4 space-y-4">
                        {questionReviews.map((question) => (
                            <QuestionReviewCard key={question.id} question={question} />
                        ))}
                    </div>
                </section>}

                {!preview && !reviewRelease?.locked && <section>
                    <h2 className="text-lg font-semibold text-slate-900">Latihan yang disarankan</h2>
                    <p className="mt-1 text-sm text-slate-500">Dipilih dari kompetensi dengan capaian terendah.</p>
                    <div className="mt-4 grid gap-4">
                        {attempt.recommendations.length === 0 ? <div className="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-500">Belum ada soal latihan tambahan pada bank soal.</div> : attempt.recommendations.map((recommendation, index) => (
                            <article key={recommendation.id} className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                <p className="text-xs font-semibold uppercase tracking-wide text-emerald-600">Latihan {index + 1} · {recommendation.competency.name}</p>
                                <p className="mt-3 font-medium leading-7 text-slate-900"><FormattedText text={recommendation.question.prompt} /></p>
                                <p className="mt-2 text-sm text-slate-500">{recommendation.reason}</p>
                            </article>
                        ))}
                    </div>
                </section>}

                {preview && retryUrl && <a href={retryUrl} className="me-3 inline-flex rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Coba lagi</a>}
                <Link href={route('assessments.index')} className="inline-flex rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Kembali ke daftar try out</Link>
            </div>
        </AuthenticatedLayout>
    );
}

import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import FormattedText from '@/Components/FormattedText';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { hasUnconfirmedBackup } from '@/Lib/AnswerQueue';

type Result = { id: number; percentage: number; correct_count: number; question_count: number; competency: { code: string; domain: string; name: string } };
type Recommendation = { id: number; reason: string; competency: { code: string; name: string }; question: { id: number; prompt: string; stimulus?: string } };
type Attempt = { public_id: string; score: number; max_score: number; summary: string; assessment: { title: string }; competency_results: Result[]; recommendations: Recommendation[] };
type QuestionReview = { id: number; position: number; prompt: string; explanation?: string; explanation_image_url?: string; explanation_image_alt?: string; is_correct: boolean };

export default function ResultPage({ attempt, questionReviews, preview = false, retryUrl }: { attempt: Attempt; questionReviews: QuestionReview[]; preview?: boolean; retryUrl?: string }) {
    const [openingChat, setOpeningChat] = useState(false);
    const [unsentBackup, setUnsentBackup] = useState<string | null>(null);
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
    const openPracticeChat = () => {
        router.post(route('attempts.practice-chat', attempt.public_id), {}, {
            onStart: () => setOpeningChat(true),
            onFinish: () => setOpeningChat(false),
        });
    };

    return (
        <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">{preview ? 'Hasil Coba Paket' : 'Hasil Try Out'}</p><h1 className="mt-1 text-2xl font-bold text-slate-900">{attempt.assessment.title}</h1></div>}>
            <Head title={preview ? 'Hasil Coba Paket' : 'Hasil Try Out'} />
            <div className="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
                {unsentBackup && <div role="alert" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"><p>Ada cadangan jawaban di browser yang belum terkonfirmasi tersimpan saat ujian ditutup. Nilai ini memakai jawaban di server. Simpan cadangan dan hubungi operator untuk pemeriksaan; cadangan tidak otomatis mengubah nilai.</p><button type="button" onClick={downloadUnsentBackup} className="mt-2 font-semibold underline">Unduh cadangan jawaban</button></div>}
                <section className="grid gap-5 rounded-2xl bg-slate-900 p-8 text-white md:grid-cols-[180px_minmax(0,1fr)] md:items-center">
                    <div>
                        <p className="text-sm text-slate-300">Capaian</p>
                        <p className="mt-1 text-5xl font-bold text-emerald-400">{percentage}%</p>
                        <p className="mt-2 text-sm text-slate-300">{attempt.score} dari {attempt.max_score} poin</p>
                        {!preview && <>
                        <button
                            type="button"
                            disabled={openingChat}
                            onClick={openPracticeChat}
                            className="mt-5 w-full rounded-xl bg-emerald-500 px-4 py-3 text-sm font-bold text-white transition hover:bg-emerald-400 disabled:cursor-wait disabled:opacity-60"
                        >
                            {openingChat ? 'Membuka chat…' : 'Latihan dengan AI →'}
                        </button>
                        <p className="mt-2 text-xs leading-5 text-slate-300">
                            AI membuat contoh soal dari materi yang paling banyak salah.
                        </p>
                        </>}
                    </div>
                    <div><h2 className="font-semibold">Ringkasan belajar</h2><p className="mt-2 leading-7 text-slate-300">{attempt.summary}</p></div>
                </section>

                <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                    <h2 className="text-lg font-semibold text-slate-900">Peta kompetensi</h2>
                    <div className="mt-5 space-y-5">
                        {attempt.competency_results.map((result) => (
                            <div key={result.id}>
                                <div className="flex justify-between gap-4 text-sm"><span className="font-medium text-slate-800">{result.competency.name}</span><span className="text-slate-500">{result.percentage}%</span></div>
                                <div className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100"><div className={`h-full rounded-full ${result.percentage < 50 ? 'bg-amber-500' : 'bg-emerald-500'}`} style={{ width: `${result.percentage}%` }} /></div>
                            </div>
                        ))}
                    </div>
                </section>

                <section>
                    <h2 className="text-lg font-semibold text-slate-900">Pembahasan soal</h2>
                    <p className="mt-1 text-sm text-slate-500">Pelajari kembali jawaban setelah try out selesai.</p>
                    <div className="mt-4 space-y-4">
                        {questionReviews.map((question) => (
                            <article key={question.id} className="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-xs font-bold uppercase tracking-wide text-slate-500">Soal {question.position}</p>
                                    <span className={`rounded-full px-2.5 py-1 text-xs font-bold ${question.is_correct ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'}`}>{question.is_correct ? 'Benar' : 'Perlu dipelajari'}</span>
                                </div>
                                <p className="mt-3 font-medium leading-7 text-slate-900"><FormattedText text={question.prompt} /></p>
                                {question.explanation
                                    ? <FormattedText text={question.explanation} className="mt-4 block whitespace-pre-wrap rounded-lg bg-indigo-50 p-4 text-sm leading-7 text-slate-700" />
                                    : !question.explanation_image_url && <p className="mt-4 text-sm italic text-slate-400">Belum ada pembahasan untuk soal ini.</p>}
                                {question.explanation_image_url && <img src={question.explanation_image_url} alt={question.explanation_image_alt || 'Gambar pembahasan soal'} className="mt-4 max-h-[32rem] w-full rounded-xl border border-slate-200 bg-white object-contain" />}
                            </article>
                        ))}
                    </div>
                </section>

                {!preview && <section>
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

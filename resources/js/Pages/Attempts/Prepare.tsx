import Modal from '@/Components/Modal';
import { DialogDescription, DialogTitle } from '@headlessui/react';
import ExamHeader from '@/Components/ExamHeader';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

type Assessment = {
    id: number;
    title: string;
    type_label: string;
    duration_minutes: number;
    question_count: number;
    start_deadline: string | null;
};

export default function Prepare({ assessment }: { assessment: Assessment }) {
    const [textScale, setTextScale] = useState<90 | 100 | 115>(100);
    const [highContrast, setHighContrast] = useState(false);
    const [starting, setStarting] = useState(false);
    const [error, setError] = useState('');
    const [showStart, setShowStart] = useState(false);
    const [now, setNow] = useState(Date.now());
    const remaining = assessment.start_deadline ? Math.max(0, Math.floor((new Date(assessment.start_deadline).getTime() - now) / 1000)) : assessment.duration_minutes * 60;

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, []);

    useEffect(() => {
        document.documentElement.classList.toggle('toa-high-contrast', highContrast);
        return () => document.documentElement.classList.remove('toa-high-contrast');
    }, [highContrast]);

    const start = () => {
        if (assessment.start_deadline && new Date(assessment.start_deadline).getTime() <= Date.now()) {
            setNow(Date.now());
            return;
        }
        setStarting(true);
        setError('');
        router.post(route('attempts.start', assessment.id), {}, {
            onError: (errors) => { setError(Object.values(errors).join(' ')); setShowStart(true); },
            onSuccess: () => setShowStart(false),
            onFinish: () => setStarting(false),
        });
    };

    return (
        <div className="min-h-[100dvh] bg-slate-100">
            <Head title={`Persiapan ${assessment.title}`} />
            <ExamHeader attempt={{ assessment }} remaining={assessment.duration_minutes * 60} preparation saveStatus="Belum dimulai" textScale={textScale} setTextScale={setTextScale} highContrast={highContrast} setHighContrast={setHighContrast} enterFullscreen={() => { void document.documentElement.requestFullscreen?.(); }} />
            <main className="mx-auto max-w-2xl px-4 py-10" style={{ fontSize: `${textScale}%` }}>
                <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
                    <h2 className="text-xl font-bold text-slate-900">Siap memulai try out?</h2>
                    <p className="mt-3 text-slate-600">{assessment.question_count} soal · Durasi paket {assessment.duration_minutes} menit.</p>
                    <p className="mt-3 leading-7 text-slate-600">Pengerjaanmu baru dicatat setelah menekan tombol Mulai. Pastikan koneksi internet siap dan baca setiap soal dengan teliti.</p>
                    <button type="button" disabled={starting} onClick={() => { setNow(Date.now()); setError(''); setShowStart(true); }} className="mt-6 min-h-12 w-full rounded-xl bg-emerald-600 px-6 py-3 font-bold text-white hover:bg-emerald-500 disabled:opacity-50">{starting ? 'Menyiapkan soal…' : 'Mulai'}</button>
                    <Link href={route('assessments.index')} className="mt-4 block text-center text-sm font-semibold text-slate-600">Kembali ke daftar try out</Link>
                </section>
            </main>
            <Modal show={showStart} onClose={() => !starting && setShowStart(false)} maxWidth="lg">
                <div className="p-6">
                    <DialogTitle className="text-lg font-bold text-slate-900">{remaining === 0 || error ? 'Tidak dapat memulai try out' : 'Mulai try out?'}</DialogTitle>
                    <DialogDescription className="mt-3 leading-7 text-slate-600">
                        {error || (remaining === 0
                            ? 'Batas mulai sudah lewat. Try out harus dimulai sebelum satu jam terakhir sesi sekolah.'
                            : `Setelah mulai, kamu mendapat waktu penuh ${assessment.duration_minutes} menit untuk mengerjakan.`)}
                    </DialogDescription>
                    {assessment.start_deadline && <p className="mt-3 text-sm text-slate-600">Batas mulai: {new Date(assessment.start_deadline).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })}.</p>}
                    <div className="mt-6 flex justify-end gap-3">
                        <button type="button" disabled={starting} onClick={() => setShowStart(false)} className="rounded-lg border border-slate-300 px-4 py-2 font-semibold text-slate-600">{remaining === 0 || error ? 'Tutup' : 'Batal'}</button>
                        {remaining > 0 && !error && <button type="button" disabled={starting} onClick={start} className="rounded-lg bg-emerald-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{starting ? 'Menyiapkan soal…' : 'Mulai sekarang'}</button>}
                    </div>
                </div>
            </Modal>
        </div>
    );
}

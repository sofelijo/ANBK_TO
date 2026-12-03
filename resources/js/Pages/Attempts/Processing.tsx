import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { gradingPollDelay } from '@/Lib/SubmitAttempt';

type Receipt = { public_id: string; title: string; received_at: string; delayed: boolean; estimated_total_seconds?: number | null };
const duration = (seconds: number) => seconds < 60 ? `${seconds} detik` : `${Math.floor(seconds / 60)} menit ${seconds % 60} detik`;
export default function Processing({ attempt }: { attempt: Receipt }) {
    const [delayed, setDelayed] = useState(attempt.delayed);
    const [estimate, setEstimate] = useState(attempt.estimated_total_seconds ?? null);
    const [now, setNow] = useState(Date.now());
    const [nextCheck, setNextCheck] = useState(Date.now());
    const [checking, setChecking] = useState(false);
    const [connectionError, setConnectionError] = useState(false);
    const elapsed = Math.max(0, Math.floor((now - new Date(attempt.received_at).getTime()) / 1000));
    const remaining = estimate === null ? null : Math.max(0, estimate - elapsed);
    const nextCheckSeconds = Math.max(0, Math.ceil((nextCheck - now) / 1000));
    useEffect(() => {
        const clock = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(clock);
    }, []);
    useEffect(() => {
        let stopped = false;
        let polls = 0;
        let timer: ReturnType<typeof setTimeout>;
        const controller = new AbortController();
        const schedule = () => {
            const delay = gradingPollDelay(polls);
            setNextCheck(Date.now() + delay);
            timer = setTimeout(check, delay);
        };
        const check = async () => {
            if (stopped) return;
            if (!document.hidden) {
                setChecking(true);
                try {
                    const response = await window.axios.get(route('attempts.grading-status', attempt.public_id), { timeout: 10000, signal: controller.signal });
                    if (stopped) return;
                    if (response.data.status === 'submitted') {
                        router.visit(route('attempts.result', attempt.public_id), { replace: true });
                        return;
                    }
                    setDelayed(Boolean(response.data.delayed));
                    setEstimate(response.data.estimated_total_seconds ?? null);
                    setConnectionError(false);
                } catch {
                    if (!stopped) setConnectionError(true);
                } finally {
                    if (!stopped) setChecking(false);
                }
            }
            polls++;
            if (!stopped) schedule();
        };
        schedule();
        return () => { stopped = true; clearTimeout(timer); controller.abort(); };
    }, [attempt.public_id]);
    return <main className="min-h-screen bg-slate-50 px-4 py-16"><Head title="Jawaban diterima" /><section className="mx-auto max-w-xl rounded-2xl border border-emerald-200 bg-white p-8 shadow-sm">
        <p className="font-semibold text-emerald-700">Jawaban sudah diterima</p>
        <h1 className="mt-2 text-2xl font-bold text-slate-900">{attempt.title}</h1>
        <p className="mt-4 text-slate-700">Ujian selesai. Jawaban telah dikunci dan nilai sedang diproses. Kamu boleh menutup halaman ini dan melihat hasilnya nanti.</p>
        <div className="mt-6 rounded-xl border border-indigo-200 bg-indigo-50 p-4">
            <div className="flex items-center gap-3">
                <svg aria-hidden="true" className="h-6 w-6 shrink-0 animate-spin text-indigo-600 motion-reduce:animate-none" viewBox="0 0 24 24" fill="none">
                    <circle cx="12" cy="12" r="9" stroke="currentColor" strokeWidth="3" opacity="0.2" />
                    <path d="M12 3a9 9 0 0 1 9 9" stroke="currentColor" strokeWidth="3" strokeLinecap="round" />
                </svg>
                <p role="status" aria-live="polite" className="font-semibold text-indigo-800">{delayed ? 'Penilaian perlu diperiksa' : connectionError ? 'Menghubungkan kembali' : 'Sedang menyiapkan hasil ujian'}</p>
            </div>
            <p className="mt-3 text-sm leading-6 text-indigo-800">
                {delayed ? 'Operator perlu memeriksa penilaian. Jawaban dan bukti penerimaanmu tetap tersimpan.' : connectionError ? 'Status belum dapat diperbarui. Kami akan mencoba lagi secara otomatis.' : remaining !== null && remaining > 0 ? `Perkiraan sisa waktu: sekitar ${duration(remaining)}.` : remaining === 0 ? 'Proses lebih lama dari perkiraan. Hasil akan muncul otomatis saat siap.' : 'Estimasi selesai belum tersedia karena data durasi penilaian belum cukup.'}
            </p>
            {remaining !== null && remaining > 0 && !delayed && !connectionError && <p className="mt-1 text-xs leading-5 text-indigo-700">Berdasarkan penilaian terakhir. Waktu dapat berubah mengikuti antrean.</p>}
            <div className="mt-4 flex flex-wrap justify-between gap-2 border-t border-indigo-200 pt-3 text-xs text-indigo-700">
                <span>Sudah menunggu {duration(elapsed)}</span>
                <span>{checking ? 'Memeriksa status…' : `Pemeriksaan berikutnya dalam ${nextCheckSeconds} detik`}</span>
            </div>
        </div>
        <dl className="mt-6 space-y-3 text-sm text-slate-600"><div><dt>Bukti penerimaan</dt><dd className="break-all font-mono">{attempt.public_id}</dd></div><div><dt>Diterima pada</dt><dd>{new Date(attempt.received_at).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' })} WIB</dd></div></dl>
        <p className="mt-5 text-sm text-slate-500">Hasil akan muncul otomatis setelah penilaian selesai.</p>
        <Link href={route('assessments.index')} className="mt-6 inline-block rounded-lg bg-emerald-600 px-5 py-3 text-sm font-semibold text-white">Kembali ke daftar ujian</Link>
    </section></main>;
}

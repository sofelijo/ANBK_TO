import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { canOpenResult, resultPollDelay, type ResultAccessStatus } from '@/Lib/SubmitAttempt';

type Receipt = {
    public_id: string; title: string; received_at: string | null; delayed: boolean;
    estimated_total_seconds?: number | null; phase?: 'grading' | 'result_wait';
    result_available_at?: string | null; result_after_seconds?: number | null;
};
const duration = (seconds: number) => seconds < 60 ? `${seconds} detik` : `${Math.floor(seconds / 60)} menit ${seconds % 60} detik`;

export default function Processing({ attempt }: { attempt: Receipt }) {
    const [phase, setPhase] = useState(attempt.phase ?? 'grading');
    const [delayed, setDelayed] = useState(attempt.delayed);
    const [estimate, setEstimate] = useState(attempt.estimated_total_seconds ?? null);
    const [resultDeadline, setResultDeadline] = useState(() => Date.now() + (attempt.result_after_seconds ?? 0) * 1000);
    const [availableAt, setAvailableAt] = useState(attempt.result_available_at ?? null);
    const [now, setNow] = useState(Date.now());
    const [nextCheck, setNextCheck] = useState(Date.now());
    const [checking, setChecking] = useState(false);
    const [connectionError, setConnectionError] = useState(false);
    const receivedTime = attempt.received_at ? Date.parse(attempt.received_at) : NaN;
    const hasReceivedTime = Number.isFinite(receivedTime);
    const elapsed = hasReceivedTime ? Math.max(0, Math.floor((now - receivedTime) / 1000)) : 0;
    const remaining = estimate === null ? null : Math.max(0, estimate - elapsed);
    const resultRemaining = Math.max(0, Math.ceil((resultDeadline - now) / 1000));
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
        const schedule = (status: ResultAccessStatus = {}) => {
            const delay = resultPollDelay(status, polls);
            setNextCheck(Date.now() + delay);
            timer = setTimeout(check, delay);
        };
        const check = async () => {
            if (stopped) return;
            if (document.hidden) { polls++; schedule(); return; }
            setChecking(true);
            let status: ResultAccessStatus = {};
            try {
                const response = await window.axios.get(route('attempts.grading-status', attempt.public_id), { timeout: 10000, signal: controller.signal });
                if (stopped) return;
                status = response.data;
                if (canOpenResult(status)) {
                    // Both grading and the server-assigned access time must be ready.
                    router.visit(route('attempts.result', attempt.public_id), {
                        replace: true,
                        onFinish: () => { if (!stopped) { polls++; schedule(); } },
                    });
                    return;
                }
                setPhase(status.status === 'submitted' ? 'result_wait' : 'grading');
                if (status.status === 'submitted' && typeof status.result_after_seconds === 'number') {
                    setResultDeadline(Date.now() + status.result_after_seconds * 1000);
                    setAvailableAt(response.data.result_available_at ?? null);
                }
                setDelayed(Boolean(response.data.delayed));
                setEstimate(response.data.estimated_total_seconds ?? null);
                setConnectionError(false);
            } catch {
                if (!stopped) setConnectionError(true);
            } finally {
                if (!stopped) setChecking(false);
            }
            polls++;
            if (!stopped) schedule(status);
        };
        schedule(attempt.phase === 'result_wait' ? { status: 'submitted', result_after_seconds: attempt.result_after_seconds } : {});
        return () => { stopped = true; clearTimeout(timer); controller.abort(); };
    }, [attempt.public_id]);
    return <main className="min-h-screen bg-slate-50 px-4 py-12"><Head title="Jawaban diterima" /><section className="mx-auto max-w-xl rounded-2xl border border-emerald-200 bg-white p-8 shadow-sm">
        <p className="font-semibold text-emerald-700">Jawaban sudah diterima</p>
        <h1 className="mt-2 text-2xl font-bold text-slate-900">{attempt.title}</h1>
        <p className="mt-4 text-slate-700">Ujian sudah dikumpulkan dan jawaban telah dikunci. Kamu boleh menutup halaman ini dan melihat hasilnya nanti.</p>
        <dl className="mt-6 space-y-3 rounded-xl bg-emerald-50 p-4 text-sm text-emerald-900">
            <div><dt className="font-semibold">Bukti penerimaan</dt><dd className="mt-1 break-all font-mono">{attempt.public_id}</dd></div>
            <div><dt className="font-semibold">Diterima pada</dt><dd className="mt-1">{hasReceivedTime ? `${new Date(receivedTime).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' })} WIB` : 'Waktu penerimaan tidak tercatat'}</dd></div>
        </dl>
        <div className="mt-6 rounded-xl border border-indigo-200 bg-indigo-50 p-4">
            <p role="status" aria-live="polite" className="font-semibold text-indigo-800">{delayed ? 'Penilaian perlu diperiksa' : connectionError ? 'Menghubungkan kembali' : phase === 'result_wait' ? 'Nilai selesai, menunggu giliran membuka hasil' : 'Nilai sedang diproses'}</p>
            <p className="mt-3 text-sm leading-6 text-indigo-800">
                {delayed ? 'Operator perlu memeriksa penilaian. Jawaban dan bukti penerimaan tetap tersimpan.'
                    : connectionError ? 'Status belum dapat diperbarui. Pemeriksaan akan dicoba lagi secara otomatis.'
                    : phase === 'result_wait' ? resultRemaining > 0 ? `Giliran membuka hasil dalam sekitar ${duration(resultRemaining)}. Hasil akan terbuka otomatis setelah giliranmu dikonfirmasi.` : 'Giliranmu sedang dikonfirmasi. Tidak perlu memuat ulang halaman.'
                    : remaining !== null && remaining > 0 ? `Perkiraan sisa penilaian: sekitar ${duration(remaining)}.`
                    : remaining === 0 ? 'Penilaian lebih lama dari perkiraan. Jawaban tetap tersimpan.' : 'Estimasi selesai belum tersedia. Hasil akan dibuka setelah penilaian dan giliran akses siap.'}
            </p>
            {phase === 'result_wait' && availableAt && <p className="mt-2 text-xs text-indigo-700">Giliran akses: {new Date(availableAt).toLocaleTimeString('id-ID', {timeZone:'Asia/Jakarta'})} WIB. Memuat ulang halaman tidak mengubah giliran.</p>}
            <div className="mt-4 flex flex-wrap justify-between gap-2 border-t border-indigo-200 pt-3 text-xs text-indigo-700">
                <span>{hasReceivedTime ? `Sejak diterima: ${duration(elapsed)}` : 'Waktu penerimaan tidak tercatat'}</span>
                <span>{checking ? 'Memeriksa status…' : `Pemeriksaan berikutnya dalam ${nextCheckSeconds} detik`}</span>
            </div>
        </div>
        <Link href={route('assessments.index')} className="mt-6 inline-block rounded-lg bg-emerald-600 px-5 py-3 text-sm font-semibold text-white">Kembali ke daftar ujian</Link>
    </section></main>;
}

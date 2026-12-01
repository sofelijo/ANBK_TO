import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

type Receipt = { public_id: string; title: string; received_at: string; delayed: boolean };
export default function Processing({ attempt }: { attempt: Receipt }) {
    const [delayed, setDelayed] = useState(attempt.delayed);
    useEffect(() => {
        let stopped = false;
        let polls = 0;
        let timer: ReturnType<typeof setTimeout>;
        const controller = new AbortController();
        const schedule = () => { timer = setTimeout(check, Math.min(60000, 10000 + polls * 2000) + Math.random() * 10000); };
        const check = async () => {
            if (stopped) return;
            if (!document.hidden) {
                try {
                    const response = await window.axios.get(route('attempts.grading-status', attempt.public_id), { timeout: 10000, signal: controller.signal });
                    if (response.data.status === 'submitted') {
                        router.visit(route('attempts.result', attempt.public_id), { replace: true });
                        return;
                    }
                    setDelayed(Boolean(response.data.delayed));
                } catch { /* Receipt is durable even if the status check fails. */ }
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
        <dl className="mt-6 space-y-3 text-sm text-slate-600"><div><dt>Bukti penerimaan</dt><dd className="break-all font-mono">{attempt.public_id}</dd></div><div><dt>Diterima pada</dt><dd>{new Date(attempt.received_at).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' })} WIB</dd></div></dl>
        {delayed && <p role="status" className="mt-5 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Penilaian tertunda dan perlu diperiksa operator. Bukti penerimaan serta jawabanmu tetap tersimpan; tidak perlu mengirim ulang.</p>}
        {!delayed && <p role="status" className="mt-5 text-sm text-slate-500">Halaman ini akan memperlihatkan hasil setelah penilaian selesai.</p>}
        <Link href={route('assessments.index')} className="mt-6 inline-block rounded-lg bg-emerald-600 px-5 py-3 text-sm font-semibold text-white">Kembali ke daftar ujian</Link>
    </section></main>;
}

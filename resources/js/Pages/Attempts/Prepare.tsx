import Modal from '@/Components/Modal';
import { ensureExamPacket, supportsExamPackets, type PacketDescriptor } from '@/Lib/ExamPackets';
import { DialogDescription, DialogTitle } from '@headlessui/react';
import ExamHeader from '@/Components/ExamHeader';
import { Head, Link, router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';

type Assessment = {
    id: number;
    title: string;
    type_label: string;
    duration_minutes: number;
    question_count: number;
    start_deadline: string | null;
    queued_until: string | null;
    session_limited: boolean;
};

export default function Prepare({ assessment, packet }: { assessment: Assessment; packet?: PacketDescriptor | null }) {
    const [packetReady, setPacketReady] = useState(() => !packet || !supportsExamPackets());
    const [packetFailed, setPacketFailed] = useState(false);
    const [inlinePacket, setInlinePacket] = useState(false);
    useEffect(() => {
        if (!packet || !supportsExamPackets()) return;
        const controller = new AbortController();
        void ensureExamPacket(packet, controller.signal, true)
            .then(() => { if (!controller.signal.aborted) setPacketReady(true); })
            .catch(() => { if (!controller.signal.aborted) setPacketFailed(true); });
        return () => controller.abort();
    }, [packet?.hash]);
    const [textScale, setTextScale] = useState<90 | 100 | 115>(100);
    const [highContrast, setHighContrast] = useState(false);
    const [starting, setStarting] = useState(false);
    const [error, setError] = useState('');
    const [showStart, setShowStart] = useState(false);
    const [now, setNow] = useState(Date.now());
    const startDeadline = assessment.start_deadline ? Date.parse(assessment.start_deadline) : Infinity;
    const queuedUntil = assessment.queued_until ? Date.parse(assessment.queued_until) : 0;
    const canStart = now < startDeadline;
    const waiting = canStart && now < queuedUntil;
    const timeAvailable = Math.max(0, Math.min(assessment.duration_minutes, Math.ceil((startDeadline - now) / 60000)));
    const formatTime = (time: number) => new Date(time).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit', timeZone: 'Asia/Jakarta' });

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 1000);
        return () => window.clearInterval(timer);
    }, []);

    useEffect(() => {
        document.documentElement.classList.toggle('toa-high-contrast', highContrast);
        return () => document.documentElement.classList.remove('toa-high-contrast');
    }, [highContrast]);

    const start = useCallback(() => {
        if (!packetReady || Date.now() < queuedUntil || Date.now() >= startDeadline) {
            setNow(Date.now());
            return;
        }
        setStarting(true);
        setError('');
        router.post(route('attempts.start', assessment.id), {}, {
            headers: { 'X-TOA-Packet': inlinePacket || !supportsExamPackets() ? '0' : '1' },
            onError: (errors) => { setError(Object.values(errors).join(' ')); setShowStart(true); },
            onSuccess: () => setShowStart(false),
            onFinish: () => setStarting(false),
        });
    }, [assessment.id, queuedUntil, startDeadline, packetReady, inlinePacket]);

    useEffect(() => {
        if (!queuedUntil || queuedUntil >= startDeadline) return;

        const timer = window.setTimeout(start, Math.max(0, queuedUntil - Date.now()) + 150);
        return () => window.clearTimeout(timer);
    }, [queuedUntil, start, startDeadline]);

    return (
        <div className="min-h-[100dvh] bg-slate-100">
            <Head title={`Persiapan ${assessment.title}`} />
            <ExamHeader attempt={{ assessment }} remaining={assessment.duration_minutes * 60} preparation saveStatus="Belum dimulai" textScale={textScale} setTextScale={setTextScale} highContrast={highContrast} setHighContrast={setHighContrast} enterFullscreen={() => { void document.documentElement.requestFullscreen?.(); }} />
            <main className="mx-auto max-w-2xl px-4 py-10" style={{ fontSize: `${textScale}%` }}>
                <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
                    <h2 className="text-xl font-bold text-slate-900">Siap memulai try out?</h2>
                    <p className="mt-3 text-slate-600">{assessment.question_count} soal · Durasi paket {assessment.duration_minutes} menit.</p>
                    {assessment.session_limited
                        ? <p className="mt-3 leading-7 text-slate-600">Tekan Mulai sekali. Jika ada antrean, soal akan terbuka otomatis saat giliranmu tiba. Timer berjalan setelah ujian dimulai dan berhenti paling lambat pukul {formatTime(startDeadline)} WIB.</p>
                        : <p className="mt-3 leading-7 text-slate-600">Pengerjaanmu baru dicatat setelah menekan tombol Mulai. Pastikan koneksi internet siap dan baca setiap soal dengan teliti.</p>}
                    {waiting && <p className="mt-3 text-sm font-medium text-slate-700" role="status">Kamu sudah masuk antrean. Perkiraan mulai pukul {formatTime(queuedUntil)} WIB. Biarkan halaman ini tetap terbuka.</p>}
                    {!canStart && <p className="mt-3 text-sm font-medium text-slate-700">Waktu untuk memulai sudah habis.</p>}
                    {packet && !packetReady && <p className="mt-3 text-sm text-slate-600" role="status">{packetFailed ? 'Persiapan soal belum berhasil.' : 'Menyiapkan soal secara bertahap. Timer ujian belum berjalan.'}</p>}
                    {packetFailed && !packetReady && <button type="button" onClick={() => { setInlinePacket(true); setPacketReady(true); }} className="mt-3 text-sm font-semibold text-emerald-700 underline">Lanjutkan dengan pemuatan biasa</button>}
                    <button type="button" disabled={starting || waiting || !canStart || !packetReady} onClick={() => {
                        if (assessment.session_limited) start();
                        else { setNow(Date.now()); setError(''); setShowStart(true); }
                    }} className="mt-6 min-h-12 w-full rounded-xl bg-emerald-600 px-6 py-3 font-bold text-white hover:bg-emerald-500 disabled:opacity-50">{!packetReady ? 'Menyiapkan soal…' : starting ? 'Menyiapkan ujian…' : waiting ? 'Dalam antrean' : 'Mulai'}</button>
                    <Link href={route('assessments.index')} className="mt-4 block text-center text-sm font-semibold text-slate-600">Kembali ke daftar try out</Link>
                </section>
            </main>
            <Modal show={showStart} onClose={() => !starting && setShowStart(false)} maxWidth="lg">
                <div className="p-6">
                    <DialogTitle className="text-lg font-bold text-slate-900">{!canStart || error ? 'Tidak dapat memulai try out' : 'Mulai try out?'}</DialogTitle>
                    <DialogDescription className="mt-3 leading-7 text-slate-600">
                        {error || (!canStart
                            ? 'Try out belum dapat dimulai atau sesi sudah berakhir.'
                            : assessment.session_limited
                                ? `Jika mulai sekarang, waktu pengerjaan sekitar ${timeAvailable} menit dan berhenti paling lambat saat sesi berakhir.`
                                : `Setelah mulai, kamu mendapat waktu ${assessment.duration_minutes} menit untuk mengerjakan.`)}
                    </DialogDescription>
                    {assessment.start_deadline && <p className="mt-3 text-sm text-slate-600">{assessment.session_limited ? 'Sesi berakhir pukul' : 'Batas mulai pukul'} {formatTime(startDeadline)} WIB.</p>}
                    <div className="mt-6 flex justify-end gap-3">
                        <button type="button" disabled={starting} onClick={() => setShowStart(false)} className="rounded-lg border border-slate-300 px-4 py-2 font-semibold text-slate-600">{!canStart || error ? 'Tutup' : 'Batal'}</button>
                        {canStart && !error && <button type="button" disabled={starting} onClick={start} className="rounded-lg bg-emerald-600 px-4 py-2 font-semibold text-white disabled:opacity-50">{starting ? 'Menyiapkan soal…' : 'Mulai sekarang'}</button>}
                    </div>
                </div>
            </Modal>
        </div>
    );
}

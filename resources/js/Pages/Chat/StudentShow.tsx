import ChatThread, { ChatMessage } from '@/Components/ChatThread';
import InputError from '@/Components/InputError';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { createPeakTrafficClock } from '@/Lib/PeakTraffic';
import { Head, Link, usePage, useForm } from '@inertiajs/react';
import { FormEvent, useEffect, useRef, useState } from 'react';

export default function StudentShow({ room, messages, chatEnabled, dailyLimit, dailyUsed }: { room: { id: number }; messages: ChatMessage[]; chatEnabled: boolean; dailyLimit: number; dailyUsed: number }) {
    const { askaPeakPolicy } = usePage().props;
    const pauseClock = useRef(createPeakTrafficClock(askaPeakPolicy));
    pauseClock.current.updatePolicy(askaPeakPolicy);
    const [peakPaused, setPeakPaused] = useState(() => Boolean(pauseClock.current.currentWindow()));
    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const refresh = () => {
            if (timer !== undefined) clearTimeout(timer);
            setPeakPaused(Boolean(pauseClock.current.currentWindow()));
            const next = pauseClock.current.nextBoundary();
            if (next !== null) timer = setTimeout(refresh, Math.min(2147483647, Math.max(1, next - Date.now())));
        };
        refresh();
        document.addEventListener('visibilitychange', refresh);
        return () => { if (timer !== undefined) clearTimeout(timer); document.removeEventListener('visibilitychange', refresh); };
    }, [askaPeakPolicy]);
    const { data, setData, post, processing, errors, reset } = useForm({ content: '' });
    const quotaAvailable = dailyUsed < dailyLimit;
    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (pauseClock.current.currentWindow()) { setPeakPaused(true); return; }
        post(route('student-chat.messages.store'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => reset(),
        });
    };

    return (
        <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Pendamping Belajar</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Teman Belajar ASKA</h1></div>}>
            <Head title="Teman Belajar ASKA" />
            <div className="mx-auto max-w-4xl px-4 py-8 sm:px-6">
                {peakPaused ? <section role="status" className="rounded-2xl border border-amber-200 bg-white p-6">
                    <h2 className="text-lg font-bold text-slate-900">ASKA dijeda selama sesi ujian ramai</h2>
                    <p className="mt-3 text-slate-600">Percakapan tersedia kembali pukul 12.30 WIB. Kamu tetap bisa mengerjakan dan mengirim ujian.</p>
                    <Link href={route('assessments.index')} className="mt-4 inline-block font-semibold text-emerald-700">Kembali ke try out →</Link>
                </section> : <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                    <div className="border-b border-slate-100 bg-slate-50 px-5 py-4">
                        <p className="text-sm text-slate-600">ASKA adalah teman belajar AI kamu. Tanya konsep materi, rencana belajar, atau pembahasan soal setelah try out.</p>
                        <p className="mt-1 text-xs text-slate-400">Percakapan dipantau guru sekolah demi keamanan dan kenyamanan belajar. Gunakan bahasa yang sopan dan jangan membagikan data pribadi.</p>
                    </div>
                    <div className="h-[58dvh] overflow-y-auto overscroll-contain p-5"><ChatThread roomId={room.id} initialMessages={messages} pausePolicy={askaPeakPolicy} /></div>
                    <form onSubmit={submit} className="border-t border-slate-100 p-4">
                        {!chatEnabled && <p className="mb-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Chat dinonaktifkan selama kamu masih mengerjakan try out.</p>}
                        {!quotaAvailable && <p className="mb-3 rounded-lg bg-slate-100 p-3 text-sm text-slate-700">Kuota chat hari ini sudah habis. Kamu dapat melanjutkan besok.</p>}
                        <div className="flex flex-col gap-3 sm:flex-row">
                            <textarea value={data.content} onChange={(event) => setData('content', event.target.value)} disabled={!chatEnabled || !quotaAvailable || processing} rows={2} maxLength={2000} placeholder="Contoh: Aku masih bingung mencari informasi penting dalam cerita…" className="min-h-20 min-w-0 flex-1 resize-none rounded-xl border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 disabled:bg-slate-100" />
                            <button disabled={!chatEnabled || !quotaAvailable || processing || !data.content.trim()} className="self-end rounded-xl bg-emerald-600 px-5 py-3 text-sm font-semibold text-white disabled:opacity-40">Kirim</button>
                        </div>
                        <div className="mt-2 flex flex-wrap justify-between gap-3"><InputError message={errors.content} /><span className="ml-auto text-xs text-slate-400">{dailyUsed}/{dailyLimit} pesan hari ini</span></div>
                    </form>
                </div>}
            </div>
        </AuthenticatedLayout>
    );
}

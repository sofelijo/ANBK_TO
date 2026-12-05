import ApplicationLogo from '@/Components/ApplicationLogo';
import { createPeakTrafficClock, guardPeakTrafficRequest, type PeakTrafficPolicy } from '@/Lib/PeakTraffic';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { PropsWithChildren, useLayoutEffect, useRef, useState } from 'react';

export default function PeakTrafficBoundary({ initialPolicy, children }: PropsWithChildren<{ initialPolicy: PeakTrafficPolicy | null }>) {
    const clock = useRef(createPeakTrafficClock(initialPolicy));
    const [activeWindow, setActiveWindow] = useState(() => clock.current.currentWindow());
    const [paused, setPaused] = useState(() => Boolean(clock.current.currentWindow()));

    useLayoutEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const refresh = () => {
            if (timer !== undefined) clearTimeout(timer);
            const active = clock.current.currentWindow();
            if (active) {
                router.cancelAll();
                setPaused(true);
            }
            setActiveWindow(active);
            const next = clock.current.nextBoundary();
            if (next !== null) timer = setTimeout(refresh, Math.min(2147483647, Math.max(1, next - Date.now())));
        };
        const stopNavigation = router.on('before', () => {
            if (clock.current.currentWindow()) {
                refresh();
                return false;
            }
        });
        const updatePolicy = router.on('navigate', event => {
            clock.current.updatePolicy((event.detail.page.props.peakTrafficPolicy as PeakTrafficPolicy | null) ?? null);
            refresh();
        });
        const requestInterceptor = axios.interceptors.request.use(config => {
            if (clock.current.currentWindow()) {
                refresh();
                throw new axios.CanceledError('Akses dihentikan sementara selama sesi ujian.');
            }
            return config;
        });
        const originalFetch = window.fetch;
        window.fetch = (...args) => {
            try {
                return guardPeakTrafficRequest(clock.current, refresh, () => originalFetch.apply(window, args));
            } catch (error) {
                return Promise.reject(error);
            }
        };
        document.addEventListener('visibilitychange', refresh);
        window.addEventListener('pageshow', refresh);
        refresh();

        return () => {
            if (timer !== undefined) clearTimeout(timer);
            stopNavigation();
            updatePolicy();
            axios.interceptors.request.eject(requestInterceptor);
            window.fetch = originalFetch;
            document.removeEventListener('visibilitychange', refresh);
            window.removeEventListener('pageshow', refresh);
        };
    }, []);

    if (!activeWindow && !paused) return children;

    // Unmount the application so page effects, chat polling, and autosave drafts stop.
    return (
        <main className="grid min-h-screen place-items-center bg-slate-50 px-6 py-12">
            <section role="status" className="w-full max-w-xl rounded-2xl border border-slate-200 bg-white p-8 shadow-sm">
                <ApplicationLogo className="h-14 w-14" />
                <p className="mt-5 font-bold text-emerald-700">TOA · Try Out Adaptif</p>
                <h1 className="mt-2 text-2xl font-bold text-slate-900">{activeWindow ? 'Akses sementara dihentikan' : 'Akses tersedia kembali'}</h1>
                <p className="mt-4 leading-7 text-slate-600">Akses Sub Admin dan Guru dihentikan selama sesi ujian ramai pada 7–10 Desember 2026, pukul 06.30–12.30 WIB.</p>
                <p className="mt-3 leading-7 text-slate-600">Siswa, operator, dan admin utama tetap dapat menggunakan TOA. Akses Anda tersedia kembali pukul 12.30 WIB.</p>
                <p className="mt-5 text-sm text-slate-500">Pengambilan data otomatis dihentikan. Halaman ini tidak memeriksa server selama pembatasan.</p>
                {!activeWindow && <a href={route('dashboard')} className="mt-5 inline-block font-semibold text-emerald-700">Buka kembali TOA →</a>}
            </section>
        </main>
    );
}

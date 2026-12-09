import type { AssessmentStartWindow } from '@/Hooks/useAssessmentStartWindow';

export default function SessionStartNotice({ window, countdown, awaitingSession }: {
    window: AssessmentStartWindow;
    countdown: string;
    awaitingSession: boolean;
}) {
    const next = window.next_schedule;
    return <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-amber-950">
        <p className="text-sm font-semibold">{window.session_ends_at
            ? `Waktu sesi ini tidak cukup untuk memulai. Sisa waktu minimal ${window.minimum_minutes} menit diperlukan.`
            : 'Belum ada sesi yang dapat dimulai saat ini.'}</p>
        {next ? <>
            <p className="mt-2 text-sm">Sesi {next.session_number} berikutnya: {new Date(next.starts_at).toLocaleString('id-ID', {
                day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta',
            })} WIB.</p>
            <p className="mt-3 text-xs font-medium">{awaitingSession ? 'Memeriksa kesiapan sesi…' : 'Sesi dimulai dalam'}</p>
            <p role="timer" aria-label="Hitung mundur sesi berikutnya" className="mt-1 text-3xl font-bold tabular-nums">{countdown}</p>
            <p className="mt-1 text-xs">jam : menit : detik</p>
        </> : <p className="mt-2 text-sm">Hubungi operator sekolah untuk penjadwalan ulang.</p>}
    </div>;
}

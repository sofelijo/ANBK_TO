import ThemeToggle from '@/Components/ThemeToggle';
import { usePage } from '@inertiajs/react';

type TextScale = 90 | 100 | 115;

type Props = {
    attempt: { assessment: { title: string; type_label: string; duration_minutes: number } };
    remaining: number;
    preview?: boolean;
    timedPreview?: boolean;
    previewExpired?: boolean;
    previewSubmitUrl?: string;
    preparation?: boolean;
    saveStatus: string;
    textScale: TextScale;
    setTextScale: (scale: TextScale) => void;
    highContrast: boolean;
    setHighContrast: (update: (value: boolean) => boolean) => void;
    enterFullscreen: () => void;
};

export default function ExamHeader({ attempt, remaining, preview = false, timedPreview = false, previewExpired = false, previewSubmitUrl, preparation = false, saveStatus, textScale, setTextScale, highContrast, setHighContrast, enterFullscreen }: Props) {
    const { auth } = usePage().props;
    const totalDurationSeconds = Math.max(1, attempt.assessment.duration_minutes * 60);
    const hours = Math.floor(remaining / 3600).toString().padStart(2, '0');
    const minutes = Math.floor((remaining % 3600) / 60).toString().padStart(2, '0');
    const seconds = (remaining % 60).toString().padStart(2, '0');
    const remainingPercentage = Math.min(100, Math.max(0, (remaining / totalDurationSeconds) * 100));
    const timerState = !preparation && remaining <= 60 ? 'critical' : !preparation && remaining <= 300 ? 'warning' : 'normal';
    const timerStyles = {
        normal: {
            card: 'border-slate-200 bg-white',
            icon: 'bg-emerald-100 text-emerald-700',
            label: 'text-slate-500',
            value: 'text-slate-950',
            progress: 'bg-emerald-500',
        },
        warning: {
            card: 'border-amber-300 bg-amber-50',
            icon: 'bg-amber-200 text-amber-800',
            label: 'text-amber-700',
            value: 'text-amber-950',
            progress: 'bg-amber-500',
        },
        critical: {
            card: 'border-rose-300 bg-rose-50',
            icon: 'bg-rose-200 text-rose-800 animate-pulse',
            label: 'text-rose-700',
            value: 'text-rose-950',
            progress: 'bg-rose-500',
        },
    }[timerState];
    return (
            <header className="z-10 shrink-0 border-b border-slate-200 bg-white/95 shadow-sm backdrop-blur">
                <div className="mx-auto flex max-w-7xl flex-wrap items-center gap-x-3 px-3 py-2 sm:px-5">
                    <div className="min-w-0 flex-1">
                        <p className="flex min-w-0 items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-emerald-600 sm:text-xs">
                            <span className={preview ? 'shrink-0' : 'hidden shrink-0 sm:inline'}>
                                {preview ? timedPreview ? 'Coba Paket' : 'Pratinjau Siswa' : attempt.assessment.type_label}
                            </span>
                            {!preview && (
                                <span title={auth.user.name} className="min-w-0 truncate font-medium normal-case tracking-normal text-slate-600">
                                    <span aria-hidden="true" className="mr-2 hidden text-slate-400 sm:inline">/</span>
                                    Peserta: {auth.user.name}
                                </span>
                            )}
                        </p>
                        <h1 className="truncate text-sm font-semibold text-slate-900 sm:text-base">
                            {attempt.assessment.title}
                        </h1>
                        {(saveStatus || (previewExpired && !previewSubmitUrl)) && <p role="status" aria-live="polite" className="mt-0.5 flex items-center gap-1.5 text-[10px] font-medium text-slate-500">
                            <span aria-hidden="true" className={`h-1.5 w-1.5 rounded-full ${preview || saveStatus === 'Tersimpan di server' ? 'bg-emerald-500' : 'bg-amber-500'}`} />
                            {previewExpired && !previewSubmitUrl ? 'Waktu coba habis · jawaban dikunci' : saveStatus}
                        </p>}
                    </div>

                    <div className="order-3 mt-2 flex basis-full items-center gap-1.5 overflow-x-auto border-t border-slate-100 pt-2 lg:order-2 lg:mt-0 lg:basis-auto lg:border-0 lg:pt-0" role="toolbar" aria-label="Pengaturan aksesibilitas ujian">
                        <span className="shrink-0 text-[11px] font-semibold text-slate-600">Teks</span>
                        {([90, 100, 115] as TextScale[]).map((scale, index) => (
                            <button
                                key={scale}
                                type="button"
                                aria-label={scale === 90 ? 'Perkecil teks ujian' : scale === 100 ? 'Gunakan ukuran teks normal' : 'Perbesar teks ujian'}
                                aria-pressed={textScale === scale}
                                onClick={() => setTextScale(scale)}
                                className={`min-h-10 min-w-10 shrink-0 rounded-lg border px-2 text-sm font-bold ${textScale === scale ? 'border-indigo-600 bg-indigo-50 text-indigo-800' : 'border-slate-300 bg-white text-slate-700'}`}
                            >
                                {index === 0 ? 'A−' : index === 1 ? 'A' : 'A+'}
                            </button>
                        ))}
                        <button
                            type="button"
                            aria-pressed={highContrast}
                            onClick={() => setHighContrast((value) => !value)}
                            className={`min-h-10 shrink-0 rounded-lg border px-2.5 text-[11px] font-bold ${highContrast ? 'border-amber-500 bg-amber-50 text-amber-900' : 'border-slate-300 bg-white text-slate-700'}`}
                        >
                            ◐ Kontras
                        </button>
                        <span className="hidden shrink-0 text-[11px] text-slate-500 2xl:inline">Alt + ←/→ pindah soal</span>
                    </div>

                    <div className="order-2 flex shrink-0 items-center gap-2 lg:order-3">
                        <ThemeToggle showLabel={false} />
                        <button
                            type="button"
                            aria-label="Aktifkan tampilan layar penuh"
                            onClick={enterFullscreen}
                            className="hidden min-h-10 rounded-xl border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-600 transition hover:bg-slate-50 xl:block"
                        >
                            Layar penuh
                        </button>

                        <div
                            role="timer"
                            aria-label={`Sisa waktu ${hours} jam ${minutes} menit ${seconds} detik`}
                            className={`rounded-xl border px-2.5 py-1.5 shadow-sm transition-colors sm:px-3 ${timerStyles.card}`}
                        >
                            <p className={`text-[8px] font-bold uppercase tracking-[0.12em] ${timerStyles.label}`}>
                                {preparation || (preview && !timedPreview) ? 'Durasi paket' : timerState === 'critical' ? 'Segera selesai' : timerState === 'warning' ? 'Waktu menipis' : 'Sisa waktu'}
                            </p>
                            <div className={`mt-0.5 flex items-baseline font-mono text-base font-black tabular-nums leading-none sm:text-lg ${timerStyles.value}`}>
                                <span>{hours}</span><span className="mx-0.5 opacity-40">:</span><span>{minutes}</span><span className="mx-0.5 opacity-40">:</span><span>{seconds}</span>
                            </div>
                        </div>
                    </div>
                </div>
                <div className="h-1 w-full bg-slate-100" aria-hidden="true">
                    <div
                        className={`h-full transition-[width,background-color] duration-1000 ease-linear ${timerStyles.progress}`}
                        style={{ width: `${preparation ? 100 : remainingPercentage}%` }}
                    />
                </div>
            </header>
    );
}

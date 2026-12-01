import { AnswerQueue, AnswerSaveError, type AnswerResponse } from '@/Lib/AnswerQueue';
import ThemeToggle from '@/Components/ThemeToggle';
import StimulusVisual, { StimulusVisualData } from '@/Components/StimulusVisual';
import PositionedImage from '@/Components/PositionedImage';
import FormattedText from '@/Components/FormattedText';
import { StimulusTextStyle } from '@/Components/StimulusText';
import StimulusDocument from '@/Components/StimulusDocument';
import FreeformStimulusDocument from '@/Components/FreeformStimulusDocument';
import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';

type ResponseValue = AnswerResponse;
type MatchingItem = { id: string; content: string };
export type ExamQuestion = {
    id: number;
    type: 'single_choice' | 'multiple_choice' | 'short_answer' | 'matching' | 'category_matrix';
    stimulus?: string;
    stimulus_text_style?: StimulusTextStyle;
    stimulus_visual?: StimulusVisualData;
    stimulus_visuals?: StimulusVisualData[];
    illustration_url?: string;
    secondary_illustration_url?: string;
    additional_illustration_urls?: string[];
    illustration_display?: { source?: string; width: number; height: number; text_position: number; document_x?: number; document_y?: number; zoom: number; offset_x: number; offset_y: number };
    secondary_illustration_display?: { width: number; document_x?: number; document_y?: number; alt?: string };
    additional_illustration_displays?: { width: number; document_x?: number; document_y?: number; alt?: string }[];
    prompt: string;
    position: number;
    numbered_options?: boolean;
    options: { id: number; label: string; content: string; image_url?: string; image_alt?: string }[];
    matching?: { left_items: MatchingItem[]; right_items: MatchingItem[] };
    matrix?: { columns: { id: string; label: string }[]; rows: { id: string; label: string; statement: string; image_url?: string; image_alt?: string }[] };
    response?: ResponseValue;
};
export type Attempt = {
    public_id: string;
    remaining_seconds: number;
    assessment: {
        title: string;
        duration_minutes: number;
        type_label: string;
        show_navigation: boolean;
        require_all_answers: boolean;
    };
    questions: ExamQuestion[];
    answer_versions?: Record<number, number>;
};
type TextScale = 90 | 100 | 115;

const matchingStyles = [
    { card: 'border-cyan-500 bg-cyan-50', badge: 'bg-cyan-500 text-white' },
    { card: 'border-blue-500 bg-blue-50', badge: 'bg-blue-500 text-white' },
    { card: 'border-emerald-500 bg-emerald-50', badge: 'bg-emerald-500 text-white' },
    { card: 'border-violet-500 bg-violet-50', badge: 'bg-violet-500 text-white' },
    { card: 'border-amber-500 bg-amber-50', badge: 'bg-amber-500 text-white' },
    { card: 'border-rose-500 bg-rose-50', badge: 'bg-rose-500 text-white' },
    { card: 'border-teal-500 bg-teal-50', badge: 'bg-teal-500 text-white' },
    { card: 'border-fuchsia-500 bg-fuchsia-50', badge: 'bg-fuchsia-500 text-white' },
];

const hasCompleteAnswer = (question: ExamQuestion, response?: ResponseValue) => {
    if (question.type === 'matching') {
        return Boolean(question.matching?.left_items.length) && Object.keys(response?.matches || {}).length === question.matching?.left_items.length;
    }

    if (question.type === 'category_matrix') {
        return Boolean(question.matrix?.rows.length) && Object.keys(response?.matrix_answers || {}).length === question.matrix?.rows.length;
    }

    return (response?.option_ids?.length || 0) > 0 || Boolean(response?.text?.trim());
};

const storedTextScale = (): TextScale => {
    try {
        const value = Number(window.localStorage.getItem('toa-exam-text-scale'));
        return [90, 100, 115].includes(value) ? value as TextScale : 100;
    } catch {
        return 100;
    }
};

const storedHighContrast = (): boolean => {
    try {
        return window.localStorage.getItem('toa-exam-high-contrast') === 'true';
    } catch {
        return false;
    }
};

export default function Show({ attempt, preview = false, timedPreview = false, previewSubmitUrl, previewSaveUrl, onClosePreview }: { attempt: Attempt; preview?: boolean; timedPreview?: boolean; previewSubmitUrl?: string; previewSaveUrl?: string; onClosePreview?: () => void }) {
    const { auth } = usePage().props;
    const closePreview = () => onClosePreview ? onClosePreview() : window.close();
    const storageKey = `toa-attempt-${attempt.public_id}`;
    const legacyStorageKey = `tka-attempt-${attempt.public_id}`;
    const persistentAnswers = !preview || Boolean(previewSaveUrl);
    const initialResponses = Object.fromEntries(attempt.questions.map((question) => [question.id, question.response || {}]));
    const [currentIndex, setCurrentIndex] = useState(() => {
        if (!persistentAnswers) return 0;
        try {
            const index = Number(window.localStorage.getItem(`${storageKey}-position`));
            return Number.isInteger(index) && index >= 0 && index < attempt.questions.length ? index : 0;
        } catch { return 0; }
    });
    const [remaining, setRemaining] = useState(() => Math.max(0, Math.ceil(attempt.remaining_seconds)));
    const previewDeadline = useRef(Date.now() + Math.max(0, attempt.remaining_seconds) * 1000);
    const previewExpired = preview && timedPreview && remaining === 0;
    const [saveStatus, setSaveStatus] = useState(preview ? timedPreview ? 'Mode coba paket' : 'Mode pratinjau · jawaban tidak disimpan' : 'Menyiapkan penyimpanan…');
    const [pendingSaveCounts, setPendingSaveCounts] = useState<Record<number, number>>({});
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [textScale, setTextScale] = useState<TextScale>(storedTextScale);
    const [highContrast, setHighContrast] = useState(storedHighContrast);
    const [selectedLeft, setSelectedLeft] = useState<Record<number, string | undefined>>({});
    const submitted = useRef(false);
    const [canEdit, setCanEdit] = useState(!persistentAnswers);
    const editorReady = useRef(!persistentAnswers);
    const [backupAvailable, setBackupAvailable] = useState(true);
    const [syncWarning, setSyncWarning] = useState<string | null>(null);
    const remainingRef = useRef(remaining);
    remainingRef.current = remaining;
    const submitLatest = useRef<(expired?: boolean) => Promise<void>>(async () => {});
    const [queue] = useState(() => {
        let stored: string | null = null;
        try { stored = !persistentAnswers ? null : window.localStorage.getItem(storageKey) ?? window.localStorage.getItem(legacyStorageKey); } catch { /* Server answers remain available. */ }
        return new AnswerQueue(initialResponses, attempt.answer_versions ?? {}, {
            online: () => window.navigator.onLine,
            send: async (answers) => {
                try {
                    const result = await window.axios.put(previewSaveUrl ?? route('attempts.answers.batch', attempt.public_id), { answers }, { timeout: 20000 });
                    return result.data.versions;
                } catch (error) {
                    const failure = error as { response?: { status: number; data?: { message?: string; code?: string } } };
                    const status = failure.response?.status;
                    if (failure.response?.data?.code === 'closed') setRemaining(0);
                    const retryable = !status || status === 429 || status >= 500;
                    throw new AnswerSaveError(failure.response?.data?.message || (retryable ? 'Penyimpanan belum berhasil; akan dicoba ulang.' : 'Jawaban belum tersinkron. Periksa sesi login atau hubungi operator.'), retryable);
                }
            },
            persist: (backup) => {
                if (!persistentAnswers) return;
                try {
                    window.localStorage.setItem(storageKey, JSON.stringify(backup));
                    window.localStorage.removeItem(legacyStorageKey);
                    setBackupAvailable(true);
                } catch { setBackupAvailable(false); }
            },
            changed: (state) => {
                setPendingSaveCounts(Object.fromEntries(state.pendingIds.map((id) => [id, 1])));
                setSyncWarning(state.status === 'blocked' ? state.message ?? 'Sinkronisasi perlu diperiksa operator.' : null);
                if (state.status === 'blocked') {
                    editorReady.current = false;
                    setCanEdit(false);
                }
                if (!submitted.current) setSaveStatus(state.status === 'saved' ? 'Tersimpan di server' : state.status === 'saving' ? 'Menyimpan…' : state.status === 'queued' ? 'Menunggu penyimpanan…' : state.message ?? 'Belum tersimpan ke server; mencoba lagi');
            },
        }, stored);
    });
    const [responses, setResponses] = useState<Record<number, ResponseValue>>(() => queue.responses);
    useEffect(() => {
        if (!persistentAnswers) return;
        try { window.localStorage.setItem(`${storageKey}-position`, String(currentIndex)); } catch { /* Navigation still works without browser storage. */ }
    }, [currentIndex, persistentAnswers, storageKey]);
    const usedFullscreen = useRef(false);
    const questionHeading = useRef<HTMLHeadingElement>(null);
    const current = attempt.questions[currentIndex];
    const answeredCount = useMemo(() => attempt.questions.filter((question) => hasCompleteAnswer(question, responses[question.id])).length, [attempt.questions, responses]);

    useEffect(() => {
        if (preview && !timedPreview) return;

        const timer = window.setInterval(() => setRemaining((value) => timedPreview && preview
            ? Math.max(0, Math.ceil((previewDeadline.current - Date.now()) / 1000))
            : Math.max(0, value - 1)), 1000);
        return () => window.clearInterval(timer);
    }, [preview, timedPreview]);

    useEffect(() => {
        try {
            window.localStorage.setItem('toa-exam-text-scale', String(textScale));
        } catch {
            // Pengaturan tetap berlaku selama halaman ujian aktif.
        }
    }, [textScale]);

    useEffect(() => {
        document.documentElement.classList.toggle('toa-high-contrast', highContrast);

        try {
            window.localStorage.setItem('toa-exam-high-contrast', String(highContrast));
        } catch {
            // Pengaturan tetap berlaku selama halaman ujian aktif.
        }

        return () => document.documentElement.classList.remove('toa-high-contrast');
    }, [highContrast]);

    useEffect(() => {
        if ((!preview || previewSubmitUrl) && canEdit && remaining === 0 && !submitted.current) void submitAttempt(true);
    }, [preview, previewSubmitUrl, remaining, canEdit]);

    useEffect(() => {
        if (!persistentAnswers) return;
        let cancelled = false;
        let release = () => {};
        const activate = () => {
            if (cancelled) return;
            editorReady.current = true;
            setCanEdit(true);
            queue.start();
        };
        if (window.navigator.locks) {
            void window.navigator.locks.request(`toa-exam-${attempt.public_id}`, { ifAvailable: true }, async (lock) => {
                if (cancelled) return;
                if (!lock) {
                    setSyncWarning('Ujian sudah terbuka di tab lain. Tutup tab tersebut, lalu muat ulang halaman ini untuk mengerjakan.');
                    return;
                }
                activate();
                await new Promise<void>((resolve) => { release = resolve; });
            }).catch(() => setSyncWarning('Tab ujian belum dapat diaktifkan. Muat ulang halaman sebelum menjawab.'));
        } else activate();
        const sync = () => {
            if (!editorReady.current) return;
            void recordEvent('connection_restored');
            if (remainingRef.current === 0) void submitLatest.current(true);
            else void queue.flush();
        };
        const offline = () => void recordEvent('connection_lost');
        const warnBeforeClosing = (event: BeforeUnloadEvent) => {
            if (!editorReady.current || !queue.hasPending()) return;
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('online', sync);
        window.addEventListener('offline', offline);
        window.addEventListener('beforeunload', warnBeforeClosing);
        return () => {
            cancelled = true;
            editorReady.current = false;
            release();
            queue.dispose();
            window.removeEventListener('online', sync);
            window.removeEventListener('offline', offline);
            window.removeEventListener('beforeunload', warnBeforeClosing);
        };
    }, [persistentAnswers, queue]);

    useEffect(() => {
        if (preview) return;

        const visibility = () => document.hidden && void recordEvent('tab_hidden');
        const fullscreen = () => usedFullscreen.current && !document.fullscreenElement && void recordEvent('fullscreen_exit');
        document.addEventListener('visibilitychange', visibility);
        document.addEventListener('fullscreenchange', fullscreen);
        return () => {
            document.removeEventListener('visibilitychange', visibility);
            document.removeEventListener('fullscreenchange', fullscreen);
        };
    }, [preview]);

    const recordEvent = async (eventType: string, payload?: Record<string, unknown>) => {
        if (preview) return;

        try {
            await window.axios.post(route('attempts.events.store', attempt.public_id), {
                event_type: eventType,
                payload,
            }, { timeout: 10000 });
        } catch {
            return;
        }
    };

    const enterFullscreen = async () => {
        try {
            await document.documentElement.requestFullscreen();
            usedFullscreen.current = true;
        } catch {
            return;
        }
    };

    const updateResponse = (question: ExamQuestion, response: ResponseValue) => {
        if (preview && (submitted.current || (timedPreview && Date.now() >= previewDeadline.current))) return;
        if (persistentAnswers && (!editorReady.current || remainingRef.current === 0 || submitted.current)) return;
        if (persistentAnswers) queue.update(question.id, response);
        setResponses((values) => ({ ...values, [question.id]: response }));
    };

    const chooseOption = (question: ExamQuestion, optionId: number) => {
        const selected = responses[question.id]?.option_ids || [];
        const optionIds = question.type === 'single_choice'
            ? [optionId]
            : selected.includes(optionId)
                ? selected.filter((id) => id !== optionId)
                : [...selected, optionId];
        updateResponse(question, { option_ids: optionIds });
    };

    const navigateSingleChoice = (event: React.KeyboardEvent<HTMLButtonElement>, question: ExamQuestion, optionIndex: number) => {
        if (question.type !== 'single_choice' || !['ArrowDown', 'ArrowRight', 'ArrowUp', 'ArrowLeft'].includes(event.key)) return;

        event.preventDefault();
        const direction = ['ArrowDown', 'ArrowRight'].includes(event.key) ? 1 : -1;
        const nextIndex = (optionIndex + direction + question.options.length) % question.options.length;
        chooseOption(question, question.options[nextIndex].id);
        window.requestAnimationFrame(() => document.getElementById(`question-${question.id}-option-${nextIndex}`)?.focus());
    };

    const chooseMatch = (question: ExamQuestion, rightId: string) => {
        const leftId = selectedLeft[question.id];
        if (!leftId) return;

        const matches = { ...(responses[question.id]?.matches || {}) };
        Object.entries(matches).forEach(([existingLeftId, existingRightId]) => {
            if (existingRightId === rightId) delete matches[existingLeftId];
        });
        matches[leftId] = rightId;
        updateResponse(question, { matches });
        setSelectedLeft((values) => ({ ...values, [question.id]: undefined }));
    };

    const chooseMatrixAnswer = (question: ExamQuestion, rowId: string, columnId: string) => {
        updateResponse(question, {
            matrix_answers: {
                ...(responses[question.id]?.matrix_answers || {}),
                [rowId]: columnId,
            },
        });
    };

    const preventQuestionContentAction = (event: React.SyntheticEvent<HTMLElement>) => {
        const target = event.target;
        if (target instanceof HTMLElement && target.closest('input, textarea')) return;

        event.preventDefault();
    };

    useEffect(() => {
        questionHeading.current?.focus({ preventScroll: true });
    }, [currentIndex]);

    useEffect(() => {
        const navigateWithKeyboard = (event: KeyboardEvent) => {
            if (!event.altKey || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;

            event.preventDefault();
            setCurrentIndex((index) => event.key === 'ArrowLeft'
                ? Math.max(0, index - 1)
                : Math.min(attempt.questions.length - 1, index + 1));
        };

        window.addEventListener('keydown', navigateWithKeyboard);
        return () => window.removeEventListener('keydown', navigateWithKeyboard);
    }, [attempt.questions.length]);

    const submitAttempt = async (timeExpired = false) => {
        if (preview && !previewSubmitUrl) {
            closePreview();
            return;
        }

        if (submitted.current || !editorReady.current) return;
        if (attempt.assessment.require_all_answers && !timeExpired && remainingRef.current > 0 && answeredCount < attempt.questions.length) {
            window.alert(`Masih ada ${attempt.questions.length - answeredCount} soal yang belum dijawab.`);
            return;
        }

        submitted.current = true;
        setIsSubmitting(true);
        if (preview && previewSubmitUrl) {
            setSaveStatus('Menghitung hasil coba…');
            let succeeded = false;
            router.post(previewSubmitUrl, {
                answers: attempt.questions.map((question) => ({ question_id: question.id, response: responses[question.id] ?? {} })),
            }, {
                onSuccess: (page) => {
                    succeeded = page.component === 'Attempts/Result';
                    if (succeeded) {
                        queue.dispose();
                        try { window.localStorage.removeItem(storageKey); window.localStorage.removeItem(`${storageKey}-position`); } catch { /* Completed results remain on the server. */ }
                    }
                },
                onError: (errors) => {
                    setSaveStatus(Object.values(errors)[0] || 'Pengiriman gagal. Coba kirim kembali.');
                },
                onFinish: () => {
                    if (!succeeded) submitted.current = false;
                    setIsSubmitting(false);
                },
            });
            return;
        }
        setSaveStatus('Menyinkronkan jawaban…');

        const synchronized = await queue.flush();
        if (!synchronized) {
            submitted.current = false;
            setIsSubmitting(false);
            setSaveStatus('Belum tersinkron; jangan tutup halaman');
            window.alert('Sebagian jawaban belum berhasil disimpan ke server. Ujian belum dikirim dari halaman ini. Jangan hapus cadangan browser; periksa koneksi atau unduh cadangan untuk operator.');
            return;
        }

        setSaveStatus('Jawaban tersimpan; mengirim…');
        let submissionSucceeded = false;
        router.post(route('attempts.submit', attempt.public_id), { answer_versions: queue.getVersions() }, {
            onSuccess: (page) => {
                if (!['Attempts/Result', 'Attempts/Processing'].includes(page.component) || queue.hasPending()) return;
                submissionSucceeded = true;
                queue.dispose();
                try { window.localStorage.removeItem(storageKey); window.localStorage.removeItem(legacyStorageKey); } catch { /* A retained backup is safe. */ }
            },
            onError: (errors) => {
                setSyncWarning(Object.values(errors)[0] || 'Pengiriman gagal; cadangan browser dipertahankan.');
                setSaveStatus('Pengiriman gagal; cadangan dipertahankan');
            },
            onFinish: () => {
                if (!submissionSucceeded) submitted.current = false;
                setIsSubmitting(false);
            },
        });
    };

    submitLatest.current = submitAttempt;
    const downloadBackup = () => {
        const url = URL.createObjectURL(new Blob([JSON.stringify({ attempt_id: attempt.public_id, ...queue.getBackup() }, null, 2)], { type: 'application/json' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = `toa-answers-${attempt.public_id}.json`;
        link.click();
        URL.revokeObjectURL(url);
    };

    const totalDurationSeconds = Math.max(1, attempt.assessment.duration_minutes * 60);
    const hours = Math.floor(remaining / 3600).toString().padStart(2, '0');
    const minutes = Math.floor((remaining % 3600) / 60).toString().padStart(2, '0');
    const seconds = (remaining % 60).toString().padStart(2, '0');
    const remainingPercentage = Math.min(100, Math.max(0, (remaining / totalDurationSeconds) * 100));
    const timerState = remaining <= 60 ? 'critical' : remaining <= 300 ? 'warning' : 'normal';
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
    const hasStimulus = Boolean(current.stimulus?.trim() || current.illustration_url || current.secondary_illustration_url || current.additional_illustration_urls?.length || current.stimulus_visual || current.stimulus_visuals?.length);

    return (
        <div className="flex min-h-[100dvh] flex-col bg-slate-100 lg:h-[100dvh] lg:min-h-0 lg:overflow-hidden">
            <Head title={`${preview ? timedPreview ? 'Coba Paket' : 'Pratinjau' : 'Mengerjakan'} ${attempt.assessment.title}`} />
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
                        <p role="status" aria-live="polite" className="mt-0.5 flex items-center gap-1.5 text-[10px] font-medium text-slate-500">
                            <span aria-hidden="true" className={`h-1.5 w-1.5 rounded-full ${preview || saveStatus === 'Tersimpan di server' ? 'bg-emerald-500' : 'bg-amber-500'}`} />
                            {previewExpired && !previewSubmitUrl ? 'Waktu coba habis · jawaban dikunci' : saveStatus}
                        </p>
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
                                {preview && !timedPreview ? 'Durasi paket' : timerState === 'critical' ? 'Segera selesai' : timerState === 'warning' ? 'Waktu menipis' : 'Sisa waktu'}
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
                        style={{ width: `${remainingPercentage}%` }}
                    />
                </div>
            </header>

            {persistentAnswers && (syncWarning || !backupAvailable) && <div role="alert" className="mx-auto w-full max-w-7xl px-3 pt-3 text-sm text-amber-800"><div className="rounded-lg border border-amber-300 bg-amber-50 p-3"><p>{syncWarning || 'Cadangan browser tidak tersedia. Jangan tutup halaman sebelum jawaban tersimpan di server.'}</p><button type="button" onClick={downloadBackup} className="mt-2 font-semibold underline">Unduh cadangan jawaban</button></div></div>}
            <div className={`mx-auto grid min-h-0 w-full lg:h-full max-w-7xl flex-1 gap-3 px-3 py-3 sm:px-5 ${attempt.assessment.show_navigation ? 'grid-rows-[auto_auto] lg:grid-cols-[200px_minmax(0,1fr)] lg:grid-rows-1' : 'grid-rows-1'}`}>
                {attempt.assessment.show_navigation && <aside aria-label="Navigasi nomor soal" className="min-h-0 rounded-xl border border-slate-200 bg-white p-2 lg:h-full lg:overflow-y-auto lg:p-3">
                    <div className="flex items-center justify-between text-sm"><span className="font-semibold text-slate-900">Navigasi</span><span className="text-slate-500">{answeredCount}/{attempt.questions.length}</span></div>
                    <div className="mt-2 flex gap-2 overflow-x-auto pb-1 lg:grid lg:grid-cols-3 lg:overflow-visible lg:pb-0">
                        {attempt.questions.map((question, index) => {
                            const answered = hasCompleteAnswer(question, responses[question.id]);
                            const isSaving = Boolean(pendingSaveCounts[question.id]);
                            return <button key={question.id} type="button" aria-label={`Buka soal ${index + 1}${answered ? ', sudah dijawab' : ', belum dijawab'}${isSaving ? ', sedang disimpan' : ''}`} aria-current={index === currentIndex ? 'step' : undefined} aria-busy={isSaving} onClick={() => setCurrentIndex(index)} className={`relative aspect-square min-h-11 min-w-11 rounded-lg text-sm font-semibold ${index === currentIndex ? 'bg-indigo-600 text-white ring-2 ring-indigo-300 ring-inset' : answered ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-500'}`}><span>{index + 1}</span>{isSaving && <span aria-hidden="true" className={`absolute right-1 top-1 h-2.5 w-2.5 animate-spin rounded-full border-2 border-current border-r-transparent ${index === currentIndex ? 'text-white' : 'text-amber-600'}`} />}</button>;
                        })}
                    </div>
                </aside>}

                <main
                    className="min-h-0 select-none overflow-hidden lg:h-full rounded-xl border border-slate-200 bg-white shadow-sm"
                    onCopy={preventQuestionContentAction}
                    onCut={preventQuestionContentAction}
                    onContextMenu={preventQuestionContentAction}
                    onDragStart={preventQuestionContentAction}
                >
                    <div className={`grid min-h-0 lg:h-full ${hasStimulus ? 'grid-rows-[auto_auto] lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:grid-rows-1' : ''}`}>
                        {hasStimulus && (
                            <aside className="min-h-0 overflow-y-auto border-b border-slate-200 bg-slate-50/60 p-4 lg:border-b-0 lg:border-r lg:p-5">
                                <div>
                                    <p className="text-xs font-semibold uppercase tracking-wider text-indigo-600">Stimulus</p>
                                    {(current.stimulus_visuals?.length ? current.stimulus_visuals : current.stimulus_visual ? [current.stimulus_visual] : []).map((visual, index) => <StimulusVisual key={`${visual.type}-${index}`} visual={visual} className="mt-3" />)}
                                    {(current.stimulus || current.illustration_url || current.secondary_illustration_url || current.additional_illustration_urls?.length) && (current.illustration_display?.source === 'template-svg'
                                        ? <StimulusDocument text={current.stimulus} style={current.stimulus_text_style} image={<>{current.illustration_url && <PositionedImage src={current.illustration_url} alt={`Ilustrasi untuk soal ${currentIndex + 1}`} width={current.illustration_display?.width || 800} height={current.illustration_display?.height || 450} className="my-3" />}{(current.additional_illustration_urls || []).map((url, index) => <PositionedImage key={url} src={url} alt={current.additional_illustration_displays?.[index]?.alt || `Ilustrasi tambahan ${index + 2}`} width={current.additional_illustration_displays?.[index]?.width || 800} height={450} className="my-3" />)}</>} className="mt-3" />
                                        : <FreeformStimulusDocument readingLayout text={current.stimulus} style={current.stimulus_text_style} imageUrl={current.illustration_url} imageAlt={`Ilustrasi untuk soal ${currentIndex + 1}`} imageLayout={{ x: current.illustration_display?.document_x, y: current.illustration_display?.document_y, width: current.illustration_display?.width }} secondaryImageUrl={current.secondary_illustration_url} secondaryImageAlt={current.secondary_illustration_display?.alt} secondaryImageLayout={{ x: current.secondary_illustration_display?.document_x, y: current.secondary_illustration_display?.document_y, width: current.secondary_illustration_display?.width }} additionalImages={(current.additional_illustration_urls || []).map((url, index) => ({ url, alt: current.additional_illustration_displays?.[index]?.alt, layout: { x: current.additional_illustration_displays?.[index]?.document_x, y: current.additional_illustration_displays?.[index]?.document_y, width: current.additional_illustration_displays?.[index]?.width } }))} className="mt-3" />)}
                                </div>
                            </aside>
                        )}

                        <section aria-labelledby={`question-heading-${current.id}`} className={`flex min-h-0 min-w-0 flex-col p-4 lg:h-full lg:p-5 ${hasStimulus ? '' : 'mx-auto w-full max-w-4xl'}`}>
                            <div className={`min-h-0 flex-1 pr-1 ${current.type === 'category_matrix' ? 'lg:flex lg:flex-col lg:overflow-hidden' : 'lg:overflow-y-auto'}`} style={{ zoom: textScale / 100 }}>
                            <p className="text-xs font-semibold text-emerald-600">Soal {currentIndex + 1} dari {attempt.questions.length}</p>
                            <h2 ref={questionHeading} id={`question-heading-${current.id}`} tabIndex={-1} className="mt-2 text-base font-semibold leading-6 text-slate-900 lg:text-lg"><FormattedText text={current.prompt} /></h2>

                            <fieldset disabled={isSubmitting || previewExpired || (persistentAnswers && (!canEdit || remaining === 0))} className={`min-w-0 [&_button:focus-visible]:outline-offset-[-3px] ${current.type === 'category_matrix' ? 'lg:flex lg:min-h-0 lg:flex-1 lg:flex-col' : ''}`}>
                            {current.type === 'category_matrix' && current.matrix ? (
                                <div className="mt-3 min-h-0 lg:flex lg:flex-1 lg:flex-col">
                                    <p className="mb-2 shrink-0 text-xs text-slate-600">Pilih satu jawaban untuk setiap pernyataan.</p>
                                    <div key={current.id} role="region" aria-label={`Tabel jawaban soal ${currentIndex + 1}`} tabIndex={0} className="min-h-0 max-h-[50dvh] overflow-auto overscroll-contain rounded-lg border border-slate-300 lg:max-h-none lg:flex-1">
                                        <table className="w-full min-w-[430px] table-fixed text-sm">
                                            <thead className="sticky top-0 z-10 border-b-2 border-slate-700 bg-slate-50 shadow-sm"><tr><th scope="col" className="w-12 p-2.5 text-center">#</th><th scope="col" className="p-2.5 text-left">Pernyataan</th>{current.matrix.columns.map((column) => <th key={column.id} scope="col" className="w-20 break-words p-2 text-center font-semibold">{column.label}</th>)}</tr></thead>
                                            <tbody>{current.matrix.rows.map((row, rowIndex) => <tr key={row.id} className="border-t border-slate-200"><td className="px-3 py-2 text-center font-semibold text-slate-600">{row.label}.</td><td className="px-3 py-2 leading-6 text-slate-800"><FormattedText text={row.statement} />{row.image_url && <img src={row.image_url} alt={row.image_alt || `Gambar pernyataan ${rowIndex + 1}`} className="mt-2 max-h-36 rounded-lg border border-slate-200 bg-white object-contain" />}</td>{current.matrix?.columns.map((column) => {
                                                const selected = responses[current.id]?.matrix_answers?.[row.id] === column.id;
                                                return <td key={column.id} className="px-3 py-2 text-center"><button type="button" role="radio" aria-checked={selected} aria-label={`${row.statement}: ${column.label}`} onClick={() => chooseMatrixAnswer(current, row.id, column.id)} className={`inline-flex h-11 w-11 items-center justify-center rounded-full border-2 text-xs font-bold transition ${selected ? 'border-blue-600 bg-blue-600 text-white' : 'border-slate-400 bg-white text-transparent hover:border-blue-500'}`}>✓</button></td>;
                                            })}</tr>)}</tbody>
                                        </table>
                                    </div>
                                </div>
                            ) : current.type === 'matching' && current.matching ? (
                        <div className="mt-4">
                            <div className="rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-800">
                                {selectedLeft[current.id]
                                    ? 'Sekarang pilih jawaban yang sesuai di lajur kanan.'
                                    : 'Pilih satu pernyataan di lajur kiri, kemudian pilih pasangannya di lajur kanan.'}
                            </div>
                            <div className={`mt-4 grid gap-5 ${hasStimulus ? '2xl:grid-cols-2' : 'md:grid-cols-2'}`}>
                                <section>
                                    <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-slate-500">Pernyataan</h3>
                                    <div className="space-y-3">
                                        {current.matching.left_items.map((item, index) => {
                                            const matched = Boolean(responses[current.id]?.matches?.[item.id]);
                                            const selected = selectedLeft[current.id] === item.id;
                                            const style = matchingStyles[index % matchingStyles.length];
                                            return <button key={item.id} type="button" aria-pressed={selected} aria-label={`Pernyataan ${index + 1}: ${item.content}${matched ? ', sudah dipasangkan' : ''}`} onClick={() => setSelectedLeft((values) => ({ ...values, [current.id]: item.id }))} className={`flex min-h-11 w-full items-start gap-3 rounded-xl border-2 p-4 text-left transition ${matched ? style.card : selected ? 'border-indigo-500 bg-indigo-50 ring-2 ring-inset ring-indigo-200' : 'border-slate-200 hover:border-indigo-300'}`}><span className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold ${matched ? style.badge : 'bg-slate-100 text-slate-500'}`}>{index + 1}</span><FormattedText text={item.content} className="leading-6 text-slate-800" /></button>;
                                        })}
                                    </div>
                                </section>
                                <section>
                                    <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-slate-500">Pilihan pasangan</h3>
                                    <div className="space-y-3">
                                        {current.matching.right_items.map((item) => {
                                            const matchedLeftId = Object.entries(responses[current.id]?.matches || {}).find(([, rightId]) => rightId === item.id)?.[0];
                                            const matchedIndex = current.matching?.left_items.findIndex((leftItem) => leftItem.id === matchedLeftId) ?? -1;
                                            const style = matchedIndex >= 0 ? matchingStyles[matchedIndex % matchingStyles.length] : null;
                                            return <button key={item.id} type="button" aria-label={`Pilihan pasangan: ${item.content}${matchedIndex >= 0 ? `, terpasang dengan pernyataan ${matchedIndex + 1}` : ''}`} onClick={() => chooseMatch(current, item.id)} className={`flex min-h-11 w-full items-start gap-3 rounded-xl border-2 p-4 text-left transition ${style ? style.card : selectedLeft[current.id] ? 'border-slate-200 hover:border-indigo-400 hover:bg-indigo-50' : 'border-slate-200'}`}><span className={`flex h-7 min-w-7 shrink-0 items-center justify-center rounded-full px-2 text-xs font-bold ${style ? style.badge : 'bg-slate-100 text-slate-400'}`}>{matchedIndex >= 0 ? matchedIndex + 1 : '○'}</span><FormattedText text={item.content} className="leading-6 text-slate-800" /></button>;
                                        })}
                                    </div>
                                </section>
                            </div>
                            {Object.keys(responses[current.id]?.matches || {}).length > 0 && <button type="button" onClick={() => updateResponse(current, { matches: {} })} className="mt-4 text-sm font-semibold text-rose-600">Reset semua pasangan</button>}
                        </div>
                            ) : current.type === 'short_answer' ? (
                        <textarea
                            value={responses[current.id]?.text || ''}
                            aria-label={`Jawaban untuk soal ${currentIndex + 1}`}
                            onChange={(event) => updateResponse(current, { text: event.target.value })}
                            rows={3}
                            maxLength={2000}
                            placeholder="Tulis jawabanmu"
                            className="mt-4 block w-full select-text rounded-xl border-slate-300 focus:border-emerald-500 focus:ring-emerald-500"
                        />
                            ) : (
                        <div className="mt-4 space-y-2" role={current.type === 'single_choice' ? 'radiogroup' : 'group'} aria-label={`Pilihan jawaban soal ${currentIndex + 1}`}>
                            {current.options.map((option, optionIndex) => {
                                const selected = responses[current.id]?.option_ids?.includes(option.id);
                                const noSingleChoiceSelected = current.type === 'single_choice' && !(responses[current.id]?.option_ids?.length);
                                return <button id={`question-${current.id}-option-${optionIndex}`} key={option.id} type="button" role={current.type === 'single_choice' ? 'radio' : 'checkbox'} aria-checked={Boolean(selected)} aria-label={`Pilihan ${option.label}: ${option.content}`} tabIndex={current.type === 'single_choice' ? (selected || (noSingleChoiceSelected && optionIndex === 0) ? 0 : -1) : 0} onKeyDown={(event) => navigateSingleChoice(event, current, optionIndex)} onClick={() => chooseOption(current, option.id)} className={`flex min-h-11 w-full items-start gap-3 rounded-xl border p-3 text-left transition ${selected ? 'border-emerald-500 bg-emerald-50 ring-1 ring-inset ring-emerald-500' : 'border-slate-200 hover:border-slate-300'}`}>{current.type === 'multiple_choice' ? <span className={`mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded border-2 text-sm font-bold ${selected ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-300 bg-white text-transparent'}`}>✓</span> : null}{(current.type === 'single_choice' || current.numbered_options) && <span className="mt-0.5 shrink-0 font-semibold text-slate-600">{option.label}</span>}<span className="min-w-0 flex-1"><FormattedText text={option.content} className="text-slate-800" />{option.image_url && <img src={option.image_url} alt={option.image_alt || `Gambar pilihan ${option.label}`} className="mt-2 max-h-48 rounded-lg border border-slate-200 bg-white object-contain" />}</span></button>;
                            })}
                        </div>
                            )}

                            </fieldset>
                            </div>

                            <div className="mt-3 flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-3">
                                <button type="button" aria-keyshortcuts="Alt+ArrowLeft" disabled={currentIndex === 0} onClick={() => setCurrentIndex((value) => value - 1)} className="min-h-11 rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 disabled:opacity-30">Sebelumnya</button>
                                {currentIndex < attempt.questions.length - 1 ? <button type="button" aria-keyshortcuts="Alt+ArrowRight" onClick={() => setCurrentIndex((value) => value + 1)} className="min-h-11 rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Berikutnya</button> : preview ? <button type="button" disabled={isSubmitting} onClick={() => previewSubmitUrl ? window.confirm('Yakin ingin menyelesaikan coba paket dan melihat hasil?') && void submitAttempt() : closePreview()} className="min-h-11 rounded-lg bg-indigo-600 px-5 py-2 text-sm font-semibold text-white disabled:cursor-wait disabled:opacity-60">{isSubmitting ? 'Menghitung hasil…' : previewSubmitUrl ? 'Selesai dan lihat hasil' : timedPreview ? 'Selesai Coba' : 'Tutup Pratinjau'}</button> : <button type="button" disabled={isSubmitting || !canEdit} onClick={() => window.confirm('Yakin ingin mengakhiri try out?') && void submitAttempt()} className="min-h-11 rounded-lg bg-emerald-600 px-5 py-2 text-sm font-semibold text-white disabled:cursor-wait disabled:opacity-60">{isSubmitting ? 'Menyimpan jawaban…' : 'Selesai dan kirim'}</button>}
                            </div>
                        </section>
                    </div>
                </main>
            </div>
        </div>
    );
}

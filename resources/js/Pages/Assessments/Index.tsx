import MobileDisclosure from '@/Components/MobileDisclosure';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import { DialogDescription, DialogTitle } from '@headlessui/react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { PageProps } from '@/types';
import { useMemo, useState } from 'react';

type SubCompetency = {
    id: number;
    parent_id: number;
    code: string;
    name: string;
    grade_level: number;
    subject_id: number | null;
};

type Assessment = {
    id: number;
    title: string;
    description?: string;
    grade_level: number;
    duration_minutes: number;
    status: string;
    subject_id?: number | null;
    competency_slots?: number[];
    questions_count: number;
    attempts_count: number;
    average_difficulty: number | null;
    subject_label: string;
    subject_kind: string;
    starts_at?: string;
    ends_at?: string;
    schedules_count?: number;
    schedules?: { id: number; school_npsn: string; starts_at: string; ends_at: string; session_number: number }[];
    settings?: { type?: 'regular' | 'together'; type_label?: string; selection_mode?: string; allowed_schedule_dates?: string[] };
    attempts?: { public_id: string; status: string }[];
    competency_coverage?: Record<number, number>;
    can_manage?: boolean;
    content_locked?: boolean;
    content_release_at?: string | null;
    source_school?: string;
};

export default function Index({
    assessments,
    canManage,
    subCompetencies,
    subjects,
    filters,
}: {
    assessments: Assessment[];
    canManage: boolean;
    subCompetencies: SubCompetency[];
    subjects: { value: string; code: string; name: string }[];
    filters: { subject?: string; type?: '' | 'regular' | 'together' };
}) {
    const isSubAdmin = usePage<PageProps>().props.auth.user.role === 'sub_admin';
    const canViewManagement = canManage || isSubAdmin;
    const [difficultySort, setDifficultySort] = useState<'default' | 'easiest' | 'hardest'>('default');
    const [quotaError, setQuotaError] = useState<string | null>(null);
    const displayedAssessments = useMemo(() => {
        if (difficultySort === 'default') return assessments;

        return [...assessments].sort((left, right) => {
            if (left.average_difficulty === null && right.average_difficulty === null) return 0;
            if (left.average_difficulty === null) return 1;
            if (right.average_difficulty === null) return -1;

            return difficultySort === 'easiest'
                ? left.average_difficulty - right.average_difficulty
                : right.average_difficulty - left.average_difficulty;
        });
    }, [assessments, difficultySort]);

    const difficultyLabel = (average: number | null) => {
        if (average === null) return 'Belum dihitung';
        if (average < 1.5) return 'Mudah';
        if (average < 2.5) return 'Sedang';
        return 'Sulit';
    };

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <p className="text-sm font-medium text-emerald-600">Pelaksanaan</p>
                        <h1 className="mt-1 text-2xl font-bold text-slate-900">
                            {canViewManagement ? 'Paket Ujian' : 'Try Out Tersedia'}
                        </h1>
                    </div>
                    {canManage && (
                        <Link
                            href={route('assessments.create')}
                            className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white"
                        >
                            Buat paket
                        </Link>
                    )}
                </div>
            }
        >
            <Head title={canViewManagement ? 'Paket Ujian' : 'Try Out'} />
            <Modal show={quotaError !== null} maxWidth="md" onClose={() => setQuotaError(null)}>
                <div className="p-6 sm:p-8">
                    <div className="mb-5 flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-100 text-amber-800">
                        <svg aria-hidden="true" className="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M22 21v-2a4 4 0 0 0-3-3.87" />
                            <circle cx="9" cy="7" r="4" />
                            <path d="M16 3.13a4 4 0 0 1 0 7.75" />
                        </svg>
                    </div>
                    <DialogTitle as="h2" className="text-xl font-bold text-slate-900">Kuota sesi sudah penuh</DialogTitle>
                    <DialogDescription className="mt-3 text-sm leading-6 text-slate-600">{quotaError}</DialogDescription>
                    <p className="mt-4 rounded-xl bg-slate-50 px-4 py-3 text-sm leading-6 text-slate-600">
                        Kamu belum memulai ujian. Kamu tetap bisa melihat paket try out lainnya.
                    </p>
                    <button type="button" onClick={() => setQuotaError(null)} className="mt-6 min-h-11 w-full rounded-xl bg-emerald-600 px-4 py-3 text-sm font-semibold text-white hover:bg-emerald-700">
                        Kembali ke daftar try out
                    </button>
                </div>
            </Modal>
            <div className="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
                <div className="mb-5 flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:flex-row sm:items-end sm:justify-between">
                    <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-row sm:gap-3">
                        <label className="text-sm font-semibold text-slate-700">
                            Mata pelajaran
                            <select value={filters.subject || ''} onChange={(event) => router.get(route('assessments.index'), { subject: event.target.value, type: filters.type || '' }, { preserveState: true, preserveScroll: true })} className="mt-1 block w-full min-w-0 sm:w-64 rounded-lg border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 sm:mt-2">
                                <option value="">Semua mata pelajaran</option>
                                {subjects.map((subject) => <option key={subject.value} value={subject.value}>{subject.code} · {subject.name}</option>)}
                                <option value="mixed">Campuran (lebih dari satu mapel)</option>
                            </select>
                        </label>
                        <label className="text-sm font-semibold text-slate-700">
                            Jenis try out
                            <select value={filters.type || ''} onChange={(event) => router.get(route('assessments.index'), { subject: filters.subject || '', type: event.target.value }, { preserveState: true, preserveScroll: true })} className="mt-1 block w-full min-w-0 sm:w-44 rounded-lg border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 sm:mt-2">
                                <option value="">Semua</option>
                                <option value="regular">Reguler</option>
                                <option value="together">Bersama</option>
                            </select>
                        </label>
                    </div>
                    {!canViewManagement && assessments.length > 1 && (
                        <label className="text-sm font-semibold text-slate-700">
                            Urutkan berdasarkan level
                            <select value={difficultySort} onChange={(event) => setDifficultySort(event.target.value as typeof difficultySort)} className="mt-1 block rounded-lg border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500 sm:mt-2">
                                <option value="default">Terbaru</option>
                                <option value="easiest">Termudah</option>
                                <option value="hardest">Tersulit</option>
                            </select>
                        </label>
                    )}
                </div>
                {assessments.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-300 bg-white p-6 text-center sm:p-12 text-slate-500">
                        Belum ada paket yang tersedia.
                    </div>
                ) : (
                    <div className="grid gap-3 sm:gap-5 md:grid-cols-2 lg:grid-cols-3">
                        {displayedAssessments.map((assessment) => {
                            const attempt = assessment.attempts?.[0];
                            const canManageAssessment = canManage && assessment.can_manage !== false;
                            const isTogether = assessment.settings?.type === 'together';
                            const schoolSchedule = assessment.schedules?.[0];
                            const starts = [assessment.starts_at, ...(isTogether ? [schoolSchedule?.starts_at] : [])].filter((value): value is string => !!value);
                            const ends = [assessment.ends_at, ...(isTogether ? [schoolSchedule?.ends_at] : [])].filter((value): value is string => !!value);
                            const effectiveStart = starts.length ? new Date(Math.max(...starts.map((value) => new Date(value).getTime()))).toISOString() : undefined;
                            const effectiveEnd = ends.length ? new Date(Math.min(...ends.map((value) => new Date(value).getTime()))).toISOString() : undefined;
                            const startsInFuture = effectiveStart && new Date(effectiveStart).getTime() > Date.now();
                            const hasEnded = effectiveEnd && new Date(effectiveEnd).getTime() <= Date.now();

                            // Sub-competency coverage for manage view
                            const slots = assessment.competency_slots ?? [];
                            const coverage = assessment.competency_coverage ?? {};
                            const relevantSubs = subCompetencies.filter(
                                (s) => s.grade_level === assessment.grade_level &&
                                       (!assessment.subject_id || s.subject_id === assessment.subject_id),
                            );
                            const coveredSlots = slots.filter((id) => (coverage[id] ?? 0) > 0);
                            const missingSlots = slots.filter((id) => !(coverage[id] > 0));
                            const hasSlots = slots.length > 0;

                            return (
                                <article
                                    key={assessment.id}
                                    className="toa-panel flex flex-col rounded-2xl border border-slate-200 bg-white p-6 shadow-sm"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-3">
                                        <span
                                            className={`rounded-full px-2.5 py-1 text-xs font-semibold ${assessment.status === 'published' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}
                                        >
                                            {assessment.status}
                                        </span>
                                        <span className="text-xs text-slate-500">Kelas {assessment.grade_level}</span>
                                    </div>

                                    <h2 className="mt-2 text-base font-semibold leading-6 text-slate-900 sm:mt-4 sm:text-lg">{assessment.title}</h2>
                                    <p className="mt-1 text-xs font-semibold uppercase tracking-wide text-indigo-600">
                                        {assessment.settings?.type_label || 'Try Out Reguler'}
                                    </p>
                                    {!canManageAssessment && assessment.source_school && <p className="mt-1 text-xs text-slate-400">Disediakan oleh {assessment.source_school}</p>}
                                    <span className={`mt-2 w-fit rounded-full px-2.5 py-1 text-xs font-semibold ${assessment.subject_kind === 'mixed' ? 'bg-fuchsia-50 text-fuchsia-700' : 'bg-blue-50 text-blue-700'}`}>{assessment.subject_label}</span>
                                    {assessment.description && <MobileDisclosure title="Deskripsi paket" className="mt-2 flex-1"><p className="text-sm leading-6 text-slate-500">{assessment.description}</p></MobileDisclosure>}

                                    {!canViewManagement && isTogether && (
                                        <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900">
                                            Try Out Bersama dikerjakan sesuai periode paket dan sesi yang diambil operator sekolah.
                                        </div>
                                    )}

                                    {/* Sub-competency coverage badge (manager only) */}
                                    {canManageAssessment && hasSlots && (
                                        <div className="mt-4 rounded-xl border border-slate-100 bg-slate-50 p-3">
                                            <div className="mb-2 flex items-center justify-between">
                                                <span className="text-xs font-semibold text-slate-600">
                                                    Cakupan kompetensi
                                                </span>
                                                <span
                                                    className={`text-xs font-bold ${coveredSlots.length === slots.length ? 'text-emerald-600' : 'text-amber-600'}`}
                                                >
                                                    {coveredSlots.length}/{slots.length}
                                                </span>
                                            </div>
                                            {/* Progress bar */}
                                            <div className="h-1.5 w-full overflow-hidden rounded-full bg-slate-200">
                                                <div
                                                    className={`h-full rounded-full transition-all ${coveredSlots.length === slots.length ? 'bg-emerald-500' : 'bg-amber-400'}`}
                                                    style={{ width: `${Math.round((coveredSlots.length / slots.length) * 100)}%` }}
                                                />
                                            </div>
                                            {/* Missing sub-competencies */}
                                            {missingSlots.length > 0 && (
                                                <div className="mt-2 space-y-1">
                                                    {missingSlots.slice(0, 3).map((id) => {
                                                        const sub = relevantSubs.find((s) => s.id === id);
                                                        if (!sub) return null;
                                                        const displayName = sub.name.length > 20 ? sub.name.substring(0, 20) + '…' : sub.name;
                                                        return (
                                                            <span
                                                                key={id}
                                                                className="mr-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-700"
                                                                title={sub.name}
                                                            >
                                                                {displayName}
                                                            </span>
                                                        );
                                                    })}
                                                    {missingSlots.length > 3 && (
                                                        <span className="text-xs text-slate-400">
                                                            +{missingSlots.length - 3} lagi belum ada soal
                                                        </span>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    <div className="mt-3 flex flex-wrap gap-x-3 gap-y-1 border-t border-slate-100 pt-3 sm:mt-5 sm:gap-4 sm:pt-4 text-xs text-slate-500">
                                        <span>{assessment.questions_count} soal</span>
                                        <span>{assessment.duration_minutes} menit</span>
                                        <span title="Rata-rata level seluruh soal yang terpasang pada paket">
                                            Level {assessment.average_difficulty?.toFixed(2) ?? '-'} · {difficultyLabel(assessment.average_difficulty)}
                                        </span>
                                        {canManageAssessment && (assessment.schedules_count || 0) > 0 && (
                                            <span>{assessment.schedules_count} sekolah terjadwal</span>
                                        )}
                                    </div>

                                    {(effectiveStart || effectiveEnd) && (
                                        <p className="mt-3 text-xs text-slate-500">
                                            {schoolSchedule && `Sesi ${schoolSchedule.session_number} · `}
                                            {effectiveStart
                                                ? `Mulai ${new Date(effectiveStart).toLocaleString('id-ID')}`
                                                : 'Tersedia sekarang'}
                                            {effectiveEnd
                                                ? ` · Tutup ${new Date(effectiveEnd).toLocaleString('id-ID')}`
                                                : ''}
                                        </p>
                                    )}

                                    {canViewManagement && isTogether && (
                                        <div className="mt-3 rounded-lg bg-indigo-50 px-3 py-2 text-xs text-indigo-800">
                                            <p>Periode: {assessment.starts_at ? new Date(assessment.starts_at).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta' }) : 'Tanpa batas mulai'} — {assessment.ends_at ? new Date(assessment.ends_at).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta' }) : 'Tanpa batas akhir'}</p>
                                            <p className="mt-1">{assessment.settings?.allowed_schedule_dates?.length ? `Tanggal sesi: ${new Date(`${assessment.settings.allowed_schedule_dates[0]}T00:00:00`).toLocaleDateString('id-ID')} – ${new Date(`${assessment.settings.allowed_schedule_dates.at(-1)}T00:00:00`).toLocaleDateString('id-ID')}` : 'Semua hari operasional dalam periode paket'} · 1 kali per siswa</p>
                                        </div>
                                    )}
                                    {assessment.content_locked ? (
                                        <div role="status" className="mt-4 rounded-lg bg-amber-50 px-3 py-3 text-sm text-amber-900">
                                            <p className="font-semibold">Soal dan pembahasan terkunci</p>
                                            <p className="mt-1">{assessment.content_release_at
                                                ? `Dibuka pada ${new Date(assessment.content_release_at).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta', dateStyle: 'long', timeStyle: 'short' })} WIB`
                                                : 'Menunggu jadwal rilis pembahasan dari Admin.'}</p>
                                        </div>
                                    ) : canManageAssessment ? (
                                        <div className="mt-4 grid grid-cols-2 gap-2">
                                            <Link
                                                href={route('assessments.show', assessment.id)}
                                                className="col-span-2 inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-lg bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-100"
                                            >
                                                Lihat Detail & Soal
                                            </Link>
                                            <Link
                                                href={route('assessments.edit', assessment.id)}
                                                className="inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                                            >
                                                Edit
                                            </Link>
                                            {assessment.questions_count > 0 && (
                                                <a href={route('assessments.preview', assessment.id)} target="_blank" rel="noopener noreferrer"
                                                    title="Coba mengerjakan dengan tampilan siswa"
                                                    className="inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                                                    Coba
                                                </a>
                                            )}
                                            {assessment.status !== 'published' && (
                                                <button
                                                    onClick={() => router.post(route('assessments.publish', assessment.id))}
                                                    className="col-span-2 min-h-11 whitespace-nowrap rounded-lg bg-slate-900 px-3 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                                                >
                                                    Terbitkan
                                                </button>
                                            )}
                                        </div>
                                    ) : canViewManagement ? (
                                        <Link
                                            href={route('assessments.show', assessment.id)}
                                            className="mt-4 rounded-lg border border-indigo-200 bg-indigo-50 px-4 py-2 text-center text-sm font-semibold text-indigo-700 hover:bg-indigo-100"
                                        >
                                            {isSubAdmin ? 'Lihat Detail & Soal' : 'Lihat paket bersama'}
                                        </Link>
                                    ) : attempt && ['submitted', 'processing'].includes(attempt.status) ? (
                                        <Link
                                            href={route('attempts.result', attempt.public_id)}
                                            className="mt-4 rounded-lg border border-emerald-600 px-4 py-2 text-center text-sm font-semibold text-emerald-700"
                                        >
                                            {attempt?.status === 'processing' ? 'Jawaban diterima · Lihat status' : 'Lihat hasil'}
                                        </Link>
                                    ) : attempt ? (
                                        <Link
                                            href={route('attempts.show', attempt.public_id)}
                                            className="mt-4 rounded-lg bg-emerald-600 px-4 py-2 text-center text-sm font-semibold text-white"
                                        >
                                            Lanjutkan
                                        </Link>
                                    ) : isTogether && !schoolSchedule ? (
                                        <button
                                            disabled
                                            className="mt-4 rounded-lg bg-amber-100 px-4 py-2 text-sm font-semibold text-amber-800"
                                        >
                                            Operator belum mengambil jadwal
                                        </button>
                                    ) : startsInFuture ? (
                                        <button
                                            disabled
                                            className="mt-4 rounded-lg bg-amber-100 px-4 py-2 text-sm font-semibold text-amber-800"
                                        >
                                            Belum dimulai
                                        </button>
                                    ) : hasEnded ? (
                                        <button
                                            disabled
                                            className="mt-4 rounded-lg bg-slate-100 px-4 py-2 text-sm font-semibold text-slate-500"
                                        >
                                            Sudah ditutup
                                        </button>
                                    ) : (
                                        <Link
                                            href={route('attempts.prepare', assessment.id)}
                                            className="mt-4 rounded-lg bg-emerald-600 px-4 py-2 text-center text-sm font-semibold text-white"
                                        >
                                            Mulai try out
                                        </Link>
                                    )}
                                    {canManage && !canManageAssessment && assessment.questions_count > 0 && (
                                        <a href={route('assessments.preview', assessment.id)} target="_blank" rel="noopener noreferrer"
                                            title="Coba mengerjakan dengan tampilan siswa"
                                            className="mt-2 rounded-lg bg-indigo-600 px-4 py-2 text-center text-sm font-semibold text-white hover:bg-indigo-500">
                                            Coba
                                        </a>
                                    )}
                                </article>
                            );
                        })}
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}

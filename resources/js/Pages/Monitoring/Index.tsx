import QuestionPdfButton from '@/Components/QuestionPdfButton';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import FormattedText from '@/Components/FormattedText';
import Modal from '@/Components/Modal';
import QuestionReviewCard from '@/Components/QuestionReviewCard';
import type { ExamQuestion } from '@/Pages/Attempts/Show';
import { Combobox, ComboboxButton, ComboboxInput, ComboboxOption, ComboboxOptions, DialogTitle } from '@headlessui/react';
import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';

type AssessmentOption = {
    id: number;
    title: string;
    grade_level: number;
    duration_minutes: number;
    attempts_count: number;
    in_progress_count: number;
    schedule?: {
        starts_at: string;
        ends_at: string;
        session_number: number;
    };
};

type SchoolOption = {
    id: number;
    name: string;
    npsn: string;
};

type CellStatus = 'correct' | 'incorrect' | 'answered' | 'unanswered';

type Monitor = {
    correctness_released: boolean;
    assessment: {
        id: number;
        title: string;
        grade_level: number;
        duration_minutes: number;
    };
    question_count: number;
    participant_count: number;
    in_progress_count: number;
    submitted_count: number;
    school_average_count: number;
    school_average_percentage: number | null;
    refreshed_at: string;
    next_refresh_at?: string;
    refresh_after_seconds?: number;
    rows: {
        attempt_id: number;
        student: {
            name: string;
            nisn?: string;
            grade_level?: number;
        };
        status: 'in_progress' | 'processing' | 'submitted';
        started_at: string;
        submitted_at?: string;
        answered_count: number;
        correctness_visible: boolean;
        correct_count: number | null;
        incorrect_count: number | null;
        score: number | null;
        max_score: number | null;
        achievement_percentage: number | null;
        achievement_is_final: boolean;
        cells: {
            position: number;
            question_id: number;
            label: string;
            answered: boolean;
            status: CellStatus;
        }[];
    }[];
};

type WeakCompetency = {
    code: string;
    name: string;
    domain: string;
    question_count: number;
    response_count: number;
    incorrect_count: number;
    incorrect_percentage: number;
};

type DifficultQuestion = {
    question_id: number;
    title: string;
    competency_code: string;
    competency_name: string;
    response_count: number;
    incorrect_count: number;
    incorrect_percentage: number;
    preview?: ExamQuestion | null;
};

type AiAnalysisResult = {
    summary: string;
    teacher_recommendations: {
        competency_code: string;
        finding: string;
        action: string;
        suggested_activity: string;
    }[];
    practice_questions: {
        source_question_id: number;
        competency_code: string;
        prompt: string;
        difficulty: number;
        options: {
            content: string;
            is_correct: boolean;
        }[];
        explanation: string;
    }[];
};

type AiAnalysis = {
    sample_size: number;
    weak_competencies: WeakCompetency[];
    difficult_questions: DifficultQuestion[];
    generation?: {
        id: number;
        status: 'pending' | 'processing' | 'completed' | 'failed';
        provider: string;
        model: string;
        is_stale: boolean;
        result?: AiAnalysisResult | null;
        error?: string | null;
        created_at: string;
        completed_at?: string | null;
    } | null;
};

const formatTime = (value?: string) =>
    value
        ? new Intl.DateTimeFormat('id-ID', {
              hour: '2-digit',
              minute: '2-digit',
              second: '2-digit',
          }).format(new Date(value))
        : '-';

const statusStyles: Record<CellStatus, string> = {
    answered: 'border-indigo-200 bg-indigo-50 text-indigo-700',
    correct: 'border-emerald-200 bg-emerald-100 text-emerald-700',
    incorrect: 'border-rose-200 bg-rose-100 text-rose-700',
    unanswered: 'border-slate-200 bg-slate-50 text-slate-400',
};

const statusLabels: Record<CellStatus, string> = {
    answered: 'Sudah dijawab',
    correct: 'Benar',
    incorrect: 'Salah',
    unanswered: 'Belum dijawab',
};

const statusIcons: Record<CellStatus, string> = {
    answered: '●',
    correct: '✓',
    incorrect: '×',
    unanswered: '–',
};

export default function Index({
    canChooseSchool,
    canDeleteAttempts,
    schools,
    selectedSchoolId,
    selectedSchool,
    assessments,
    selectedAssessmentId,
    monitor,
    aiAnalysis,
    contentLocked,
}: {
    canChooseSchool: boolean;
    canDeleteAttempts: boolean;
    schools: SchoolOption[];
    selectedSchoolId?: number;
    selectedSchool?: SchoolOption | null;
    assessments: AssessmentOption[];
    selectedAssessmentId?: number;
    monitor?: Monitor | null;
    aiAnalysis?: AiAnalysis | null;
    contentLocked?: boolean;
}) {
    const [schoolQuery, setSchoolQuery] = useState('');
    const [mobileLimit, setMobileLimit] = useState(20);
    const [selectedAttemptIds, setSelectedAttemptIds] = useState<number[]>([]);
    const [showDeletion, setShowDeletion] = useState(false);
    const deletion = useForm({ school_id: selectedSchoolId, attempt_ids: [] as number[], confirmation: '' });
    const selectedRows = (monitor?.rows ?? []).filter(row => selectedAttemptIds.includes(row.attempt_id));
    const closeDeletion = () => {
        if (!deletion.processing) setShowDeletion(false);
    };
    const openDeletion = () => {
        deletion.clearErrors();
        deletion.setData({ school_id: selectedSchoolId, attempt_ids: selectedRows.map(row => row.attempt_id), confirmation: '' });
        setShowDeletion(true);
    };
    useEffect(() => {
        setSelectedAttemptIds([]);
        setShowDeletion(false);
        setMobileLimit(20);
    }, [selectedSchoolId, selectedAssessmentId]);
    const [sort, setSort] = useState<{column:'name' | 'progress' | 'achievement'; direction:'asc' | 'desc'}>({column:'name',direction:'asc'});
    const sortBy = (column: typeof sort.column) => setSort(current => ({column, direction:current.column === column ? (current.direction === 'asc' ? 'desc' : 'asc') : column === 'name' ? 'asc' : 'desc'}));
    const sortIcon = (column: typeof sort.column) => <svg aria-hidden="true" className="h-3 w-3 shrink-0" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round"><path d={sort.column !== column ? 'M5 6l3-3 3 3M5 10l3 3 3-3' : sort.direction === 'asc' ? 'M4 9l4-4 4 4' : 'M4 7l4 4 4-4'} /></svg>;
    const sortedRows = useMemo(() => [...(monitor?.rows ?? [])].sort((left,right) => {
        const names = left.student.name.localeCompare(right.student.name,'id-ID',{sensitivity:'base',numeric:true});
        const value = sort.column === 'name' ? names : sort.column === 'progress' ? left.answered_count-right.answered_count : (left.achievement_percentage ?? 0)-(right.achievement_percentage ?? 0);
        return (sort.direction === 'asc' ? value : -value) || names || left.attempt_id-right.attempt_id;
    }), [monitor?.rows, sort]);
    const filteredSchools = schoolQuery.trim() === ''
        ? schools
        : schools.filter((school) => `${school.name} ${school.npsn}`.toLocaleLowerCase('id-ID').includes(schoolQuery.trim().toLocaleLowerCase('id-ID')));

    const [refreshAvailableAt, setRefreshAvailableAt] = useState(() => Date.now() + (monitor?.refresh_after_seconds ?? 120) * 1000);
    const [refreshNow, setRefreshNow] = useState(Date.now);
    const [refreshing, setRefreshing] = useState(false);
    const refreshInFlight = useRef(false);
    useEffect(() => {
        setRefreshAvailableAt(Date.now() + (monitor?.refresh_after_seconds ?? 120) * 1000);
        setRefreshNow(Date.now());
    }, [selectedSchoolId, selectedAssessmentId, monitor?.refreshed_at, monitor?.refresh_after_seconds]);
    useEffect(() => {
        // This clock updates the button only; reaching zero never fetches data.
        const timer = window.setInterval(() => {
            const now = Date.now();
            setRefreshNow(now);
            if (now >= refreshAvailableAt) window.clearInterval(timer);
        }, 1000);
        return () => window.clearInterval(timer);
    }, [refreshAvailableAt]);
    const refreshSeconds = Math.max(0, Math.ceil((refreshAvailableAt - refreshNow) / 1000));
    const refreshCountdown = `${Math.floor(refreshSeconds / 60)}:${String(refreshSeconds % 60).padStart(2, '0')}`;
    const refreshMonitoring = () => {
        if (!selectedAssessmentId || showDeletion || deletion.processing || refreshInFlight.current || Date.now() < refreshAvailableAt) return;
        refreshInFlight.current = true;
        setRefreshing(true);
        setRefreshAvailableAt(Date.now() + 120000);
        setRefreshNow(Date.now());
        router.reload({
            only: ['monitor', 'aiAnalysis'],
            onFinish: () => { refreshInFlight.current = false; setRefreshing(false); },
        });
    };

    const selectSchool = (schoolId: string) => {
        setSchoolQuery('');
        router.get(
            route('monitoring.index'),
            schoolId ? { school_id: schoolId } : {},
            { preserveState: true, replace: true },
        );
    };

    const selectAssessment = (assessmentId: string) => {
        router.get(
            route('monitoring.index'),
            {
                ...(canChooseSchool && selectedSchoolId ? { school_id: selectedSchoolId } : {}),
                ...(assessmentId ? { assessment_id: assessmentId } : {}),
            },
            { preserveState: true, replace: true },
        );
    };

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                    <div>
                        <p className="text-sm font-medium text-emerald-600">
                            {canChooseSchool ? 'Pemantauan Lintas Sekolah' : 'Pelaksanaan Sekolah'}
                        </p>
                        <h1 className="mt-1 text-2xl font-bold text-slate-900">
                            {canChooseSchool ? 'Monitoring TO Lintas Sekolah' : 'Monitoring TO Serentak'}
                        </h1>
                    </div>
                    <div className="flex flex-wrap items-center gap-3 sm:justify-end">
                        <div className="text-xs text-slate-500 sm:text-right">
                            <p>Monitoring diperbarui manual</p>
                            {monitor && <p className="mt-1">Terakhir diperbarui · {formatTime(monitor.refreshed_at)} · Refresh manual, jeda 2 menit berlaku juga saat muat ulang halaman.</p>}
                        </div>
                        {monitor && !contentLocked && (canChooseSchool || monitor.correctness_released) && <QuestionPdfButton label="Download soal paket (PDF)" load={async () => {
                            const response = await window.axios.get(route('monitoring.package-questions', selectedAssessmentId));
                            return response.data;
                        }} />}
                        {monitor && !contentLocked && <a href={route('monitoring.export', {
                            assessment_id: selectedAssessmentId,
                            ...(canChooseSchool && selectedSchoolId ? { school_id: selectedSchoolId } : {}),
                        })} className="inline-flex min-h-10 items-center justify-center rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                            Unduh Excel
                        </a>}
                        <button type="button" onClick={refreshMonitoring} disabled={!selectedAssessmentId || refreshing || refreshSeconds > 0 || showDeletion || deletion.processing} className="inline-flex min-h-10 items-center justify-center rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-100 disabled:cursor-not-allowed disabled:opacity-50">
                            {refreshing ? 'Memperbarui…' : refreshSeconds > 0 ? `Refresh (${refreshCountdown})` : 'Refresh monitoring'}
                        </button>
                    </div>
                </div>
            }
        >
            <Head title="Monitoring TO" />

            {canDeleteAttempts && <Modal show={showDeletion} closeable={!deletion.processing} onClose={closeDeletion}>
                <form className="space-y-4 p-6" onSubmit={event => {
                    event.preventDefault();
                    deletion.delete(route('admin.attempts.destroy', selectedAssessmentId), {
                        preserveScroll: true,
                        onSuccess: () => { setShowDeletion(false); setSelectedAttemptIds([]); deletion.reset(); },
                    });
                }}>
                    <DialogTitle className="text-lg font-bold text-slate-900">Hapus riwayat pengerjaan?</DialogTitle>
                    <p className="text-sm text-slate-700">{selectedSchool?.name} · NPSN {selectedSchool?.npsn}<br />{monitor?.assessment.title}</p>
                    <ul className="max-h-40 overflow-y-auto rounded-lg bg-slate-50 p-3 text-sm text-slate-700">
                        {selectedRows.map(row => <li key={row.attempt_id}>{row.student.name} · {row.student.nisn || '-'}{row.status !== 'submitted' ? ' · Belum selesai' : ''}</li>)}
                    </ul>
                    <p className="text-sm text-rose-700">Sebanyak {deletion.data.attempt_ids.length} riwayat akan dihapus permanen, termasuk jawaban, nilai, rekomendasi, dan percakapan terkait pengerjaan. Pengerjaan yang masih berlangsung akan dihentikan. Siswa dapat memulai kembali sesuai jadwal yang berlaku.</p>
                    <p className="text-sm text-slate-600">Akun siswa, paket try out, jadwal, dan bank soal tetap tersimpan.</p>
                    <label className="block text-sm font-semibold text-slate-700" htmlFor="delete-attempt-confirmation">Ketik HAPUS untuk mengonfirmasi</label>
                    <input id="delete-attempt-confirmation" autoComplete="off" value={deletion.data.confirmation} onChange={event => deletion.setData('confirmation', event.target.value)} disabled={deletion.processing} className="block w-full rounded-lg border-slate-300 text-sm focus:border-rose-500 focus:ring-rose-500" />
                    {Object.values(deletion.errors).length > 0 && <p role="alert" className="text-sm text-rose-700">{Object.values(deletion.errors)[0]}</p>}
                    <div className="flex justify-end gap-3">
                        <button type="button" onClick={closeDeletion} disabled={deletion.processing} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold disabled:opacity-50">Batal</button>
                        <button type="submit" disabled={deletion.processing || deletion.data.confirmation !== 'HAPUS'} className="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-50">{deletion.processing ? 'Menghapus...' : 'Hapus permanen'}</button>
                    </div>
                </form>
            </Modal>}

            <div className="mx-auto max-w-[1600px] space-y-6 px-4 py-8 sm:px-6 lg:px-8">
                <section className={`grid gap-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm ${canChooseSchool ? 'md:grid-cols-2' : ''}`}>
                    {canChooseSchool && <div className="block text-sm font-semibold text-slate-700">
                        <span id="monitor-school-label">Pilih Sekolah</span>
                        <Combobox immediate value={selectedSchool || null} onChange={(school: SchoolOption | null) => school && selectSchool(String(school.id))} by="id">
                            <div className="relative mt-2">
                                <ComboboxInput aria-labelledby="monitor-school-label" displayValue={(school: SchoolOption | null) => school ? `${school.name} · NPSN ${school.npsn}` : ''} onChange={(event) => setSchoolQuery(event.target.value)} onFocus={(event) => event.currentTarget.select()} placeholder="Cari nama sekolah atau NPSN..." className="block w-full rounded-xl border-slate-300 pe-10 text-sm focus:border-emerald-500 focus:ring-emerald-500" />
                                <ComboboxButton aria-label="Buka pilihan sekolah" className="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-xl text-slate-500 hover:bg-slate-50">⌄</ComboboxButton>
                                <ComboboxOptions className="absolute z-30 mt-2 max-h-72 w-full overflow-auto rounded-xl border border-slate-200 bg-white p-1 shadow-xl empty:hidden">
                                    {filteredSchools.length === 0 ? <div className="px-3 py-4 text-center text-sm font-normal text-slate-500">Sekolah atau NPSN tidak ditemukan.</div> : filteredSchools.map((school) => <ComboboxOption key={school.id} value={school} className="group cursor-pointer rounded-lg px-3 py-2.5 text-sm font-normal text-slate-700 data-[focus]:bg-emerald-50 data-[focus]:text-emerald-800 data-[selected]:font-semibold">
                                        <span className="block truncate">{school.name}</span>
                                        <span className="mt-0.5 block font-mono text-xs text-slate-500 group-data-[focus]:text-emerald-700">NPSN {school.npsn}</span>
                                    </ComboboxOption>)}
                                </ComboboxOptions>
                            </div>
                        </Combobox>
                    </div>}
                    <label className="block text-sm font-semibold text-slate-700">
                        Pilih Try Out
                        <select
                            value={selectedAssessmentId || ''}
                            onChange={(event) => selectAssessment(event.target.value)}
                            className="mt-2 block w-full rounded-xl border-slate-300 text-sm focus:border-emerald-500 focus:ring-emerald-500"
                        >
                            {assessments.length === 0 && (
                                <option value="">Belum ada TO terjadwal atau dikerjakan</option>
                            )}
                            {assessments.map((assessment) => (
                                <option key={assessment.id} value={assessment.id}>
                                    {assessment.title} · Kelas {assessment.grade_level} · {assessment.in_progress_count} sedang mengerjakan
                                </option>
                            ))}
                        </select>
                    </label>
                </section>

                {!monitor ? (
                    <section className="rounded-2xl border border-dashed border-slate-300 bg-white p-12 text-center">
                        <p className="font-semibold text-slate-800">
                            {contentLocked ? 'Belum ada data yang dapat ditampilkan' : <>Belum ada aktivitas Try Out{selectedSchool ? ` di ${selectedSchool.name}` : ''}</>}
                        </p>
                        <p className="mt-2 text-sm text-slate-500">
                            {contentLocked ? 'Rekap nilai tersedia di Laporan.' : canChooseSchool ? 'Pilih sekolah lain atau tunggu sampai siswa sekolah ini mulai mengerjakan.' : 'Ambil jadwal sekolah terlebih dahulu. Peserta akan muncul setelah mulai mengerjakan.'}
                        </p>
                    </section>
                ) : (
                    <>
                        <section className="toa-summary-grid grid grid-cols-2 gap-3 sm:gap-4 sm:grid-cols-2 xl:grid-cols-5">
                            <SummaryCard label="Peserta masuk" value={monitor.participant_count} tone="slate" />
                            <SummaryCard label="Sedang mengerjakan" value={monitor.in_progress_count} tone="amber" />
                            <SummaryCard label="Sudah selesai" value={monitor.submitted_count} tone="emerald" />
                            <SummaryCard label="Rata-rata sekolah" value={monitor.school_average_percentage === null ? '—' : `${monitor.school_average_percentage.toLocaleString('id-ID', { maximumFractionDigits: 2 })}%`} tone="indigo" />
                            <SummaryCard label="Jumlah soal" value={monitor.question_count} tone="indigo" />
                        </section>

                        {aiAnalysis ? (
                            <AiAnalysisPanel
                                key={`${selectedSchoolId}-${selectedAssessmentId}`}
                                analysis={aiAnalysis}
                            />
                        ) : <section className="rounded-2xl border border-dashed border-indigo-200 bg-indigo-50/50 p-5 sm:p-6">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <h2 className="font-bold text-slate-900">Analisis pembelajaran sekolah</h2>
                                <span className="rounded-full bg-white px-3 py-1 text-xs font-semibold text-indigo-700">Coming soon</span>
                            </div>
                            <p className="mt-2 text-sm text-slate-600">Statistik kompetensi, soal sulit, dan rekomendasi pembelajaran akan segera hadir.</p>
                        </section>}

                        <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                            <div className="flex flex-col justify-between gap-3 border-b border-slate-200 px-5 py-4 lg:flex-row lg:items-center">
                                <div>
                                    <h2 className="font-bold text-slate-900">
                                        {monitor.assessment.title}
                                    </h2>
                                    <p className="mt-1 text-xs text-slate-500">
                                        Kelas {monitor.assessment.grade_level} · {monitor.assessment.duration_minutes} menit · Nomor mengikuti urutan soal masing-masing siswa
                                    </p>
                                </div>
                                <div className="flex flex-wrap gap-3 text-xs font-medium text-slate-600">
                                    <Legend status="answered" />
                                    {monitor.correctness_released && <><Legend status="correct" /><Legend status="incorrect" /></>}
                                    <Legend status="unanswered" />
                                </div>
                            </div>

                            {canDeleteAttempts && monitor.rows.length > 0 && (
                                <div className="flex flex-wrap items-center gap-4 border-b border-slate-200 px-5 py-3">
                                    <label className="flex items-center gap-2 text-sm text-slate-700">
                                        <input type="checkbox" checked={selectedRows.length === Math.min(monitor.rows.length, 500)} onChange={event => setSelectedAttemptIds(event.target.checked ? monitor.rows.slice(0, 500).map(row => row.attempt_id) : [])} className="rounded border-slate-300 text-rose-600 focus:ring-rose-500" />
                                        Pilih semua{monitor.rows.length > 500 ? ' (maks. 500 per penghapusan)' : ''}
                                    </label>
                                    <button type="button" disabled={selectedRows.length === 0} onClick={openDeletion} className="rounded-lg border border-rose-200 px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-50">Hapus hasil terpilih ({selectedRows.length})</button>
                                </div>
                            )}
                            {monitor.rows.length === 0 ? (
                                <div className="p-12 text-center text-sm text-slate-500">
                                    Belum ada siswa yang mulai mengerjakan TO ini.
                                </div>
                            ) : (
                                <>
                                <div className="space-y-3 bg-slate-50 p-3 md:hidden">
                                    <label className="block text-xs font-semibold text-slate-600">Urutkan peserta
                                        <select value={`${sort.column}-${sort.direction}`} onChange={event => {
                                            const [column, direction] = event.target.value.split('-') as [typeof sort.column, typeof sort.direction];
                                            setSort({ column, direction });
                                            setMobileLimit(20);
                                        }} className="mt-1 block min-h-11 w-full rounded-lg border-slate-300 text-sm">
                                            <option value="name-asc">Nama A–Z</option><option value="name-desc">Nama Z–A</option>
                                            <option value="progress-desc">Progres terbanyak</option><option value="progress-asc">Progres paling sedikit</option>
                                            <option value="achievement-desc">Capaian tertinggi</option><option value="achievement-asc">Capaian terendah</option>
                                        </select>
                                    </label>
                                    {sortedRows.slice(0, mobileLimit).map(row => <article key={row.attempt_id} className="rounded-xl border border-slate-200 bg-white p-4">
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="min-w-0">
                                                <h3 className="font-semibold text-slate-900">{row.student.name}</h3>
                                                <p className="mt-1 font-mono text-xs text-slate-500">NISN {row.student.nisn || '—'}</p>
                                            </div>
                                            <span className={`shrink-0 rounded-full px-2 py-1 text-xs font-semibold ${row.status === 'submitted' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}>{row.status === 'submitted' ? 'Selesai' : row.status === 'processing' ? 'Dinilai' : 'Aktif'}</span>
                                        </div>
                                        <dl className="mt-4 grid grid-cols-2 gap-3 text-sm">
                                            <div><dt className="text-xs text-slate-500">Progres jawaban</dt><dd className="mt-1 font-bold text-slate-900">{row.answered_count}/{monitor.question_count} soal</dd>{row.correctness_visible && <dd className="mt-1 text-xs text-slate-500">{row.correct_count} benar · {row.incorrect_count} salah</dd>}</div>
                                            <div><dt className="text-xs text-slate-500">Capaian{row.achievement_percentage != null ? row.achievement_is_final ? ' final' : ' sementara' : ''}</dt><dd className="mt-1 font-bold text-emerald-700">{row.achievement_percentage != null ? `${row.achievement_percentage}%` : '—'}</dd><dd className="mt-1 text-xs text-slate-500">{row.score != null ? `${row.score}/${row.max_score} poin` : 'Tersedia setelah selesai dinilai'}</dd></div>
                                        </dl>
                                        <details className="mt-3 border-t border-slate-100">
                                            <summary className="min-h-11 cursor-pointer py-3 text-sm font-semibold text-indigo-700">Jawaban per soal</summary>
                                            <div className="grid grid-cols-5 gap-2 pb-2 sm:grid-cols-8">
                                                {Array.from({ length: monitor.question_count }, (_, index) => {
                                                    const cell = row.cells[index];
                                                    const status = cell?.status || 'unanswered';
                                                    return <span key={index} aria-label={`Soal ${index + 1}: ${statusLabels[status]}${cell ? `, ${cell.label}` : ''}`} className={`flex min-h-11 flex-col items-center justify-center rounded-lg border text-xs font-semibold ${statusStyles[status]}`}><span>{index + 1}</span><span aria-hidden="true">{statusIcons[status]}</span></span>;
                                                })}
                                            </div>
                                        </details>
                                        {canDeleteAttempts && <label className="mt-2 flex min-h-11 items-center gap-2 border-t border-slate-100 pt-2 text-sm text-slate-600"><input type="checkbox" checked={selectedAttemptIds.includes(row.attempt_id)} disabled={!selectedAttemptIds.includes(row.attempt_id) && selectedRows.length >= 500} onChange={event => setSelectedAttemptIds(ids => event.target.checked ? [...ids, row.attempt_id] : ids.filter(id => id !== row.attempt_id))} className="rounded border-slate-300 text-rose-600" />Pilih hasil {row.student.name}</label>}
                                    </article>)}
                                    {sortedRows.length > mobileLimit && <button type="button" onClick={() => setMobileLimit(limit => limit + 20)} className="min-h-11 w-full rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700">Tampilkan 20 peserta lagi</button>}
                                    <p className="text-xs text-slate-500">Menampilkan {Math.min(mobileLimit, sortedRows.length)} dari {sortedRows.length} peserta.</p>
                                </div>
                                <div className="hidden overflow-x-auto md:block" role="region" aria-label="Tabel monitoring jawaban siswa, geser ke samping untuk melihat semua soal" tabIndex={0}>
                                    <table style={{width:`calc(var(--monitor-name) + var(--monitor-progress) + var(--monitor-score) + ${monitor.question_count*44}px)`}} className="table-fixed border-separate border-spacing-0 text-xs [--monitor-name:112px] [--monitor-progress:96px] [--monitor-score:80px] sm:[--monitor-name:176px] sm:[--monitor-progress:128px] sm:[--monitor-score:112px]">
                                        <colgroup><col style={{width:'var(--monitor-name)'}} /><col style={{width:'var(--monitor-progress)'}} /><col style={{width:'var(--monitor-score)'}} />{Array.from({length:monitor.question_count},(_,i)=><col key={i} style={{width:44}} />)}</colgroup>
                                        <thead>
                                            <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                                                <th scope="col" aria-sort={sort.column==='name' ? sort.direction==='asc'?'ascending':'descending':'none'} className="sticky left-0 z-30 border-b border-r border-slate-200 bg-slate-50 px-2 py-1 text-left">
                                                    <button type="button" onClick={()=>sortBy('name')} className="flex min-h-9 w-full items-center justify-between gap-1 whitespace-nowrap text-left text-[10px] font-semibold uppercase tracking-normal sm:text-xs">Nama Siswa {sortIcon('name')}</button>
                                                </th>
                                                <th scope="col" aria-sort={sort.column==='progress' ? sort.direction==='asc'?'ascending':'descending':'none'} className="sm:sticky sm:left-[var(--monitor-name)] z-30 border-b border-r border-slate-200 bg-slate-50 px-2 py-1 text-left">
                                                    <button type="button" onClick={()=>sortBy('progress')} className="flex min-h-9 w-full items-center justify-between gap-1 whitespace-nowrap text-left text-[10px] font-semibold uppercase tracking-normal sm:text-xs">Progres {sortIcon('progress')}</button>
                                                </th>
                                                <th scope="col" aria-sort={sort.column==='achievement' ? sort.direction==='asc'?'ascending':'descending':'none'} className="sm:sticky sm:left-[calc(var(--monitor-name)+var(--monitor-progress))] z-30 border-b border-r border-slate-200 bg-slate-50 px-2 py-1 text-left shadow-[3px_0_6px_-3px_rgba(0,0,0,0.2)]">
                                                    <button type="button" onClick={()=>sortBy('achievement')} className="flex min-h-9 w-full items-center justify-between gap-1 whitespace-nowrap text-left text-[10px] font-semibold uppercase tracking-normal sm:text-xs">Capaian {sortIcon('achievement')}</button>
                                                </th>
                                                {Array.from({ length: monitor.question_count }, (_, index) => (
                                                    <th key={index} scope="col" className="h-11 border-b border-r border-slate-200 text-center">
                                                        {index + 1}
                                                    </th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {sortedRows.map((row) => (
                                                <tr key={row.attempt_id} className="group hover:bg-slate-50/70">
                                                    <td className="sticky left-0 z-20 border-b border-r border-slate-200 bg-white px-2 py-2 group-hover:bg-slate-50">
                                                        {canDeleteAttempts && <label className="mb-1 flex items-center gap-1.5 text-[10px] text-slate-600">
                                                            <input type="checkbox" aria-label={`Pilih hasil ${row.student.name}`} checked={selectedAttemptIds.includes(row.attempt_id)} disabled={!selectedAttemptIds.includes(row.attempt_id) && selectedRows.length >= 500} onChange={event => setSelectedAttemptIds(ids => event.target.checked ? [...ids, row.attempt_id] : ids.filter(id => id !== row.attempt_id))} className="rounded border-slate-300 text-rose-600 focus:ring-rose-500" />
                                                            Pilih hasil
                                                        </label>}
                                                        <p title={row.student.name} className="truncate text-xs font-semibold text-slate-900 sm:text-sm">
                                                            {row.student.name}
                                                        </p>
                                                        <p className="mt-1 truncate font-mono text-[10px] text-slate-500 sm:text-[11px]">
                                                            NISN {row.student.nisn || '-'}
                                                        </p>
                                                    </td>
                                                    <td className="sm:sticky sm:left-[var(--monitor-name)] z-20 border-b border-r border-slate-200 bg-white px-2 py-2 group-hover:bg-slate-50">
                                                        <div className="space-y-1">
                                                            <span title={row.status === 'submitted' ? 'Selesai' : row.status === 'processing' ? 'Menunggu nilai' : 'Sedang mengerjakan'} className={`inline-block whitespace-nowrap rounded-full px-1 py-0.5 text-[10px] font-bold uppercase ${row.status === 'submitted' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'}`}>
                                                                <span className="sm:hidden">{row.status === 'submitted' ? 'Selesai' : row.status === 'processing' ? 'Dinilai' : 'Aktif'}</span>
                                                                <span className="hidden sm:inline">{row.status === 'submitted' ? 'Selesai' : row.status === 'processing' ? 'Menunggu nilai' : 'Mengerjakan'}</span>
                                                            </span>
                                                            <span className="block text-[11px] font-semibold tabular-nums text-slate-700">
                                                                {row.answered_count}/{monitor.question_count} soal
                                                            </span>
                                                        </div>
                                                        {row.correctness_visible && <p aria-label={`${row.correct_count} benar, ${row.incorrect_count} salah`} className="mt-1 text-[11px] tabular-nums text-slate-500">
                                                            {row.correct_count} ✓ · {row.incorrect_count} ×
                                                        </p>}
                                                    </td>
                                                    <td className="sm:sticky sm:left-[calc(var(--monitor-name)+var(--monitor-progress))] z-20 border-b border-r border-slate-200 bg-white px-2 py-2 group-hover:bg-slate-50 shadow-[3px_0_6px_-3px_rgba(0,0,0,0.2)]">
                                                        {row.achievement_percentage != null ? <>
                                                            <p className="text-base font-bold tabular-nums text-emerald-600 sm:text-lg">{row.achievement_percentage}%</p>
                                                            <p className="truncate text-[10px] tabular-nums text-slate-500 sm:text-[11px]">{row.score}/{row.max_score} poin</p>
                                                            <p title={row.achievement_is_final ? 'Nilai akhir setelah penilaian selesai' : 'Capaian sementara dari jawaban yang sudah tersimpan; dapat berubah selama ujian'} className="text-[10px] font-medium text-slate-500">{row.achievement_is_final ? 'Final' : 'Sementara'}</p>
                                                            <div aria-hidden="true" className="mt-1 h-1 w-full overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-emerald-500" style={{width:`${Math.min(100, Math.max(0, row.achievement_percentage))}%`}} /></div>
                                                        </> : <>
                                                            <p className="text-xl font-semibold text-slate-400">—</p>
                                                            <p className="mt-1 text-[10px] text-slate-500">Tersedia setelah selesai dinilai</p>
                                                        </>}
                                                    </td>
                                                    {Array.from({ length: monitor.question_count }, (_, index) => {
                                                        const cell = row.cells[index];
                                                        const status = cell?.status || 'unanswered';

                                                        return (
                                                            <td key={index} className="border-b border-r border-slate-200 p-1 text-center">
                                                                <span
                                                                    title={cell ? `Nomor ${index + 1}: ${statusLabels[status]} · ${cell.label}` : 'Tidak ada soal pada posisi ini'}
                                                                    className={`inline-flex h-8 w-8 items-center justify-center rounded-lg border text-sm font-bold ${statusStyles[status]}`}
                                                                >
                                                                    {statusIcons[status]}
                                                                </span>
                                                            </td>
                                                        );
                                                    })}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                                </>
                            )}
                        </section>

                    </>
                )}
            </div>
        </AuthenticatedLayout>
    );
}

function AiAnalysisPanel({
    analysis,
}: {
    analysis: AiAnalysis;
}) {
    const [selectedQuestion, setSelectedQuestion] = useState<DifficultQuestion | null>(null);
    const generation = analysis.generation;
    const result = generation?.status === 'completed' ? generation.result : null;

    return (
        <section className="overflow-hidden rounded-2xl border border-indigo-200 bg-white shadow-sm">
            <Modal show={Boolean(selectedQuestion?.preview)} maxWidth="4xl" onClose={() => setSelectedQuestion(null)}>
                <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-3">
                    <DialogTitle className="font-bold text-slate-900">Pratinjau soal</DialogTitle>
                    <button type="button" aria-label="Tutup pratinjau soal" onClick={() => setSelectedQuestion(null)} className="inline-flex h-11 w-11 items-center justify-center rounded-lg text-xl text-slate-600 hover:bg-slate-100">×</button>
                </div>
                <div className="max-h-[75dvh] overflow-y-auto overscroll-contain p-4">
                    {selectedQuestion?.preview && <QuestionReviewCard showAnswers={false} heading="Isi soal" question={{...selectedQuestion.preview, is_correct:false, correct_option_ids:[], accepted_answers:[], correct_matches:{}, correct_matrix_answers:{}}} />}
                </div>
            </Modal>
            <div className="bg-gradient-to-r from-indigo-700 via-indigo-600 to-violet-600 px-5 py-5 text-white sm:px-6">
                <div className="flex flex-col justify-between gap-4 lg:flex-row lg:items-center">
                    <div className="flex items-start gap-3">
                        <span className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white/15 text-xl font-bold ring-1 ring-white/25">
                            AI
                        </span>
                        <div>
                            <p className="text-xs font-semibold uppercase tracking-[0.2em] text-indigo-100">
                                Analisis pembelajaran sekolah
                            </p>
                            <h2 className="mt-1 text-xl font-bold">
                                Rekomendasi guru & latihan penguatan
                            </h2>
                            <p className="mt-1 max-w-3xl text-sm leading-6 text-indigo-100">
                                Rekomendasi pembelajaran dan latihan penguatan berbantuan AI akan segera hadir.
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        disabled
                        className="inline-flex min-w-52 cursor-not-allowed items-center justify-center rounded-xl bg-white/15 px-4 py-2.5 text-sm font-bold text-white ring-1 ring-white/25"
                    >
                        Analisis AI — Coming soon
                    </button>
                </div>
            </div>

            <div className="space-y-6 p-5 sm:p-6">
                {analysis.sample_size === 0 ? (
                    <div className="rounded-xl border border-dashed border-slate-300 bg-slate-50 px-5 py-8 text-center">
                        <p className="font-semibold text-slate-800">Belum ada hasil yang dapat dianalisis</p>
                        <p className="mt-1 text-sm text-slate-500">
                            Tombol AI aktif setelah minimal satu siswa menyelesaikan paket.
                        </p>
                    </div>
                ) : (
                    <>
                        <div>
                            <div className="flex flex-wrap items-end justify-between gap-2">
                                <div>
                                    <h3 className="font-bold text-slate-900">Indikasi kompetensi terlemah</h3>
                                    <p className="mt-1 text-xs text-slate-500">
                                        Berdasarkan {analysis.sample_size} pengerjaan selesai · semakin tinggi persentase, semakin perlu diprioritaskan
                                    </p>
                                </div>
                                {generation?.is_stale && (
                                    <span className="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-700">
                                        Ada hasil siswa yang lebih baru
                                    </span>
                                )}
                            </div>
                            <div className="mt-4 grid gap-3 lg:grid-cols-3">
                                {analysis.weak_competencies.map((competency, index) => (
                                    <div key={competency.code} className="rounded-xl border border-slate-200 bg-slate-50 p-4">
                                        <div className="flex items-start justify-between gap-3">
                                            <div>
                                                <p className="text-[11px] font-bold uppercase tracking-wide text-slate-400">
                                                    Prioritas {index + 1} · {competency.domain}
                                                </p>
                                                <p className="mt-1 font-semibold text-slate-900">{competency.name}</p>
                                            </div>
                                            <span className="rounded-lg bg-rose-100 px-2.5 py-1 text-sm font-bold text-rose-700">
                                                {competency.incorrect_percentage}% salah
                                            </span>
                                        </div>
                                        <div className="mt-3 h-2 overflow-hidden rounded-full bg-slate-200">
                                            <div
                                                className="h-full rounded-full bg-rose-500"
                                                style={{ width: `${Math.min(100, competency.incorrect_percentage)}%` }}
                                            />
                                        </div>
                                        <p className="mt-2 text-xs text-slate-500">
                                            {competency.question_count} soal
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div>
                            <h3 className="font-bold text-slate-900">Soal yang paling banyak salah</h3>
                            <div className="mt-3 grid gap-2 md:grid-cols-2 xl:grid-cols-5">
                                {analysis.difficult_questions.map((question, index) => (
                                    <div key={question.question_id} className="rounded-xl border border-slate-200 p-3">
                                        <div className="flex items-center justify-between gap-2"><p className="text-[11px] font-bold uppercase tracking-wide text-indigo-600">
                                            Peringkat {index + 1}
                                        </p><button type="button" aria-label={`Lihat soal peringkat ${index + 1}`} title="Lihat stimulus, soal, dan pilihan jawaban" disabled={!question.preview} onClick={() => setSelectedQuestion(question)} className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-slate-200 text-indigo-600 hover:bg-indigo-50 disabled:opacity-40">
                                            <svg aria-hidden="true" className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z" /><circle cx="12" cy="12" r="3" /></svg>
                                        </button></div>
                                        <p className="mt-1 line-clamp-2 text-sm font-semibold text-slate-800" title={question.title}>
                                            {question.title}
                                        </p>
                                        <p className="mt-2 text-xs text-slate-500">{question.competency_name}</p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </>
                )}

                {result && (
                    <>
                        <div className="rounded-2xl border border-indigo-100 bg-indigo-50/70 p-5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h3 className="font-bold text-indigo-950">Ringkasan AI</h3>
                                <span className="text-[11px] font-medium text-indigo-500">
                                    {generation?.provider} · {generation?.model}
                                </span>
                            </div>
                            <p className="mt-3 whitespace-pre-line text-sm leading-7 text-indigo-950">
                                {result.summary}
                            </p>
                        </div>

                        <div>
                            <h3 className="font-bold text-slate-900">Tindak lanjut untuk Bapak/Ibu Guru</h3>
                            <div className="mt-3 grid gap-4 lg:grid-cols-3">
                                {result.teacher_recommendations.map((recommendation, index) => {
                                    const competency = analysis.weak_competencies.find(
                                        (item) => item.code === recommendation.competency_code,
                                    );

                                    return (
                                        <article key={`${recommendation.competency_code}-${index}`} className="rounded-xl border border-slate-200 p-4">
                                            <p className="text-xs font-bold uppercase tracking-wide text-indigo-600">
                                                {competency?.name || recommendation.competency_code}
                                            </p>
                                            <div className="mt-3 space-y-3 text-sm leading-6 text-slate-700">
                                                <div>
                                                    <p className="text-xs font-bold text-slate-900">Temuan</p>
                                                    <p>{recommendation.finding}</p>
                                                </div>
                                                <div>
                                                    <p className="text-xs font-bold text-slate-900">Yang perlu ditingkatkan</p>
                                                    <p>{recommendation.action}</p>
                                                </div>
                                                <div className="rounded-lg bg-emerald-50 p-3 text-emerald-900">
                                                    <p className="text-xs font-bold">Aktivitas yang disarankan</p>
                                                    <p>{recommendation.suggested_activity}</p>
                                                </div>
                                            </div>
                                        </article>
                                    );
                                })}
                            </div>
                        </div>

                        <div>
                            <div>
                                <h3 className="font-bold text-slate-900">Contoh latihan penguatan dari AI</h3>
                                <p className="mt-1 text-xs text-slate-500">
                                    Soal baru dibuat dari konsep yang paling banyak salah. Guru tetap perlu meninjau kunci dan redaksi sebelum diberikan kepada siswa.
                                </p>
                            </div>
                            <div className="mt-4 grid gap-4 xl:grid-cols-2">
                                {result.practice_questions.map((question, questionIndex) => {
                                    const competency = analysis.weak_competencies.find(
                                        (item) => item.code === question.competency_code,
                                    );

                                    return (
                                        <article key={`${question.source_question_id}-${questionIndex}`} className="rounded-2xl border border-slate-200 p-5">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <span className="rounded-full bg-indigo-100 px-2.5 py-1 text-[11px] font-bold text-indigo-700">
                                                    Latihan {questionIndex + 1} · Kesulitan {question.difficulty}
                                                </span>
                                                <span className="text-[11px] font-medium text-slate-400">
                                                    {competency?.name || question.competency_code}
                                                </span>
                                            </div>
                                            <p className="mt-4 text-sm font-semibold leading-6 text-slate-900">
                                                <FormattedText text={question.prompt} />
                                            </p>
                                            <div className="mt-3 grid gap-2 sm:grid-cols-2">
                                                {question.options.map((option, optionIndex) => (
                                                    <div
                                                        key={optionIndex}
                                                        className={`flex items-start gap-2 rounded-lg border px-3 py-2 text-sm ${
                                                            option.is_correct
                                                                ? 'border-emerald-300 bg-emerald-50 text-emerald-900'
                                                                : 'border-slate-200 bg-slate-50 text-slate-700'
                                                        }`}
                                                    >
                                                        <span className="font-bold">{String.fromCharCode(65 + optionIndex)}.</span>
                                                        <FormattedText text={option.content} />
                                                        {option.is_correct && (
                                                            <span className="ms-auto text-[10px] font-bold uppercase text-emerald-700">Kunci</span>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                            <div className="mt-3 rounded-lg bg-slate-100 px-3 py-2 text-xs leading-5 text-slate-600">
                                                <span className="font-bold text-slate-800">Pembahasan: </span>
                                                <FormattedText text={question.explanation} />
                                            </div>
                                        </article>
                                    );
                                })}
                            </div>
                        </div>
                    </>
                )}
            </div>
        </section>
    );
}

function SummaryCard({ label, value, tone }: { label: string; value: number | string; tone: 'slate' | 'amber' | 'emerald' | 'indigo' }) {
    const tones = {
        slate: 'bg-slate-100 text-slate-700',
        amber: 'bg-amber-100 text-amber-700',
        emerald: 'bg-emerald-100 text-emerald-700',
        indigo: 'bg-indigo-100 text-indigo-700',
    };

    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p className="text-sm font-medium text-slate-500">{label}</p>
            <span className={`mt-3 inline-flex min-w-14 justify-center rounded-xl px-3 py-2 text-2xl font-bold ${tones[tone]}`}>
                {value}
            </span>
        </div>
    );
}

function Legend({ status }: { status: CellStatus }) {
    return (
        <span className="inline-flex items-center gap-1.5">
            <span className={`inline-flex h-6 w-6 items-center justify-center rounded-md border font-bold ${statusStyles[status]}`}>
                {statusIcons[status]}
            </span>
            {statusLabels[status]}
        </span>
    );
}

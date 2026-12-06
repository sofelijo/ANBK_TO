import StudentPresenceStatus, { type StudentPresenceData } from '@/Components/StudentPresenceStatus';
import MobileDisclosure from '@/Components/MobileDisclosure';
import StudentLoginAccessControl from '@/Components/StudentLoginAccessControl';
import StudentAccountActions from '@/Components/StudentAccountActions';
import StudentLoginCardsButton from '@/Components/StudentLoginCardsButton';
import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { FormEvent, useEffect, useState } from 'react';

type Student = {
    id: number;
    name: string;
    nisn?: string;
    parent_email?: string;
    grade_level?: number;
    is_active: boolean;
    is_online: boolean;
    working_on: string | null;
    approved_at?: string;
    attempts_count: number;
    completed_attempts_count: number;
    last_login_at?: string | null;
    last_seen_at?: string | null;
    checked_at?: string;
    refresh_after_seconds?: number;
    registered_at: string;
    student_login_restricted: boolean;
    student_login_schedule_id: number | null;
    login_schedule_label: string | null;
    school?: { id: number; name: string; npsn: string; grade_level?: number | null };
};

type Props = {
    school?: { id: number; name: string; npsn: string; grade_level?: number | null };
    schools: { id: number; name: string; npsn: string; grade_level?: number | null }[];
    canChooseSchool: boolean;
    canManageLoginAccess: boolean;
    loginSchedules: { id: number; school_npsn: string; grade_level: number; label: string }[];
    studentTemplateUrl: string;
    selectionStudents?: SelectedStudent[];
    students: {
        data: Student[];
        links: { url?: string; label: string; active: boolean }[];
        from?: number;
        to?: number;
        total: number;
    };
    filters: { search?: string; grade?: number; status?: string; school_id?: number; activity?: string; login_access?: string; schedule_date?: string; session_number?: number; login_history?: string; exam_progress?: string };
    importResult?: { imported: number; errors: { row: number; message: string }[] } | null;
    summary: { total: number; active: number; pending: number; inactive: number };
};

type SelectedStudent = Pick<Student, 'id' | 'name' | 'nisn' | 'parent_email' | 'attempts_count'>;

export default function Index({ school, schools, canChooseSchool, canManageLoginAccess, loginSchedules, studentTemplateUrl, students, filters, summary, importResult }: Props) {
    const [presenceById, setPresenceById] = useState<Record<number, StudentPresenceData>>({});
    useEffect(() => setPresenceById({}), [students.data]);
    const [selectedStudents, setSelectedStudents] = useState<SelectedStudent[]>([]);
    const [selectingAll, setSelectingAll] = useState(false);
    const [selectionError, setSelectionError] = useState('');
    const selected = selectedStudents.map(student => student.id);
    const filterKey = JSON.stringify([filters.search || '', filters.grade || '', filters.status || '', filters.school_id || '', filters.activity || '', filters.login_access || '', filters.schedule_date || '', filters.session_number || '', filters.login_history || '', filters.exam_progress || '']);
    useEffect(() => { setSelectedStudents([]); setSelectionError(''); }, [filterKey]);
    const allSelected = students.total > 0 && selectedStudents.length === students.total;
    const selectAll = (checked: boolean) => {
        if (!checked) { setSelectedStudents([]); return; }
        setSelectingAll(true);
        setSelectionError('');
        router.reload({
            only: ['selectionStudents'],
            onSuccess: page => {
                const items = page.props.selectionStudents as SelectedStudent[] | undefined;
                if (Array.isArray(items)) setSelectedStudents(items);
                else setSelectionError('Belum dapat memilih semua siswa. Silakan coba lagi.');
            },
            onError: () => setSelectionError('Belum dapat memilih semua siswa. Silakan coba lagi.'),
            onFinish: () => setSelectingAll(false),
        });
    };
    const [search, setSearch] = useState(filters.search || '');
    const [grade, setGrade] = useState(filters.grade?.toString() || '');
    const [status, setStatus] = useState(filters.status || '');
    const [schoolId, setSchoolId] = useState(filters.school_id?.toString() || '');
    const [activity, setActivity] = useState(filters.activity || '');
    const [loginAccess, setLoginAccess] = useState(filters.login_access || '');
    const [scheduleDate, setScheduleDate] = useState(filters.schedule_date || '');
    const [sessionNumber, setSessionNumber] = useState(filters.session_number?.toString() || '');
    const [loginHistory, setLoginHistory] = useState(filters.login_history || '');
    const [examProgress, setExamProgress] = useState(filters.exam_progress || '');
    const [filtering, setFiltering] = useState(false);
    useEffect(() => {
        setSearch(filters.search || ''); setGrade(filters.grade?.toString() || '');
        setStatus(filters.status || ''); setSchoolId(filters.school_id?.toString() || '');
        setActivity(filters.activity || ''); setLoginAccess(filters.login_access || '');
        setScheduleDate(filters.schedule_date || ''); setSessionNumber(filters.session_number?.toString() || '');
        setLoginHistory(filters.login_history || ''); setExamProgress(filters.exam_progress || '');
    }, [filterKey]);
    const [manualOpen, setManualOpen] = useState(false);
    const [importOpen, setImportOpen] = useState(false);
    const manual = useForm({ school_id: school?.id || '', name: '', nisn: '', password: '', parent_email: '' });
    const upload = useForm<{ school_id: number | string; file: File | null }>({ school_id: school?.id || '', file: null });
    const targetSchool = canChooseSchool ? schools.find((item) => item.id === Number(schoolId)) : school;
    const canCreate = !!targetSchool?.grade_level;
    const openManual = () => {
        manual.clearErrors();
        manual.setData('school_id', canChooseSchool ? schoolId : school?.id || '');
        setManualOpen(true);
    };
    const openImport = () => {
        upload.clearErrors();
        upload.setData({ school_id: canChooseSchool ? schoolId : school?.id || '', file: null });
        setImportOpen(true);
    };
    const createStudent = (event: FormEvent) => {
        event.preventDefault();
        manual.post(route('school.students.store'), { preserveScroll: true, onSuccess: () => { setManualOpen(false); manual.reset('name', 'nisn', 'password', 'parent_email'); } });
    };
    const importStudents = (event: FormEvent) => {
        event.preventDefault();
        upload.post(route('school.students.import'), { preserveScroll: true, forceFormData: true, onSuccess: () => { setImportOpen(false); upload.reset('file'); } });
    };


    const filterParameters = () => ({
        search: search || undefined, grade: grade || undefined, status: status || undefined,
        school_id: schoolId || undefined, activity: activity || undefined,
        login_access: loginAccess || undefined, schedule_date: scheduleDate || undefined,
        session_number: sessionNumber || undefined, login_history: loginHistory || undefined,
        exam_progress: examProgress || undefined,
    });
    const applyFilters = (reset = false) => {
        if (filtering) return;
        router.get(route('school.students.index'), reset ? {} : filterParameters(), {
            preserveState: true, preserveScroll: true, replace: true,
            onStart: () => setFiltering(true), onFinish: () => setFiltering(false),
        });
    };
    const filter = (event: FormEvent) => { event.preventDefault(); applyFilters(); };
    const hasFilters = Object.values(filterParameters()).some(Boolean) || Object.values(filters).some(Boolean);

    return (
        <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Administrasi</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Data Siswa</h1><p className="mt-1 text-sm text-slate-500">{school ? <>{school.name} · NPSN <span className="font-semibold text-slate-700">{school.npsn}</span></> : 'Semua sekolah'}</p></div>}>
            <Head title="Data Siswa" />
            <div className="mx-auto max-w-7xl space-y-4 px-4 py-4 sm:space-y-6 sm:py-8 sm:px-6 lg:px-8">
                <section className="toa-summary-grid grid grid-cols-2 gap-3 sm:gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <SummaryCard label="Total siswa" value={summary.total} />
                    <SummaryCard label="Akun aktif" value={summary.active} tone="emerald" />
                    <SummaryCard label="Menunggu persetujuan" value={summary.pending} tone="amber" />
                    <SummaryCard label="Akun nonaktif" value={summary.inactive} tone="slate" />
                </section>

                <MobileDisclosure title="Tambah, impor & cetak siswa"><section className="toa-panel flex flex-col justify-between gap-4 rounded-xl border border-slate-200 bg-white p-5 sm:flex-row sm:items-center">
                    <div><h2 className="font-semibold text-slate-900">Buat akun siswa</h2><p className="mt-1 text-sm text-slate-500">Akun langsung aktif. Kelas otomatis mengikuti jenjang sekolah. Siswa login dengan NISN dan password dari operator.</p>{!canCreate && <p className="mt-1 text-xs text-amber-700">Pilih sekolah dengan jenjang yang sudah terdata. Jenjang disinkronkan melalui login Admin Sudin.</p>}</div>
                    <div className="flex flex-wrap gap-2">
                        <StudentLoginCardsButton students={students.data} label="Cetak kartu halaman ini" />
                        <a href={studentTemplateUrl} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Unduh Template Excel</a>
                        <button type="button" disabled={!canCreate} onClick={openImport} className="rounded-lg border border-indigo-300 px-4 py-2 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-40">Impor Excel</button>
                        <button type="button" disabled={!canCreate} onClick={openManual} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-500 disabled:opacity-40">Tambah Siswa</button>
                    </div>
                </section></MobileDisclosure>

                {importResult && <section role="status" className="toa-panel rounded-xl border border-indigo-200 bg-indigo-50 p-5">
                    <h2 className="font-semibold text-indigo-900">Hasil impor Excel</h2>
                    <p className="mt-1 text-sm text-indigo-800">{importResult.imported} akun siswa dibuat. {importResult.errors.length} baris tidak diimpor. Akun yang sudah ada tidak diubah.</p>
                    {importResult.errors.length > 0 && <div className="mt-3 max-h-64 overflow-auto rounded-lg bg-white p-3"><ul className="space-y-2 text-sm text-rose-700">{importResult.errors.map((error) => <li key={error.row}><strong>Baris {error.row}:</strong> {error.message}</li>)}</ul></div>}
                </section>}

                <section className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                    <MobileDisclosure title="Tentang akses login siswa"><p className="border-b bg-indigo-50 px-5 py-3 text-sm text-indigo-900">Akses login: pilih Bebas login atau satu sesi sekolah per siswa. Untuk akses terbatas, siswa hanya bisa masuk dan menggunakan akun selama sesi pilihannya berlangsung. Semua waktu menggunakan WIB.</p></MobileDisclosure>
                    <div className="space-y-3 border-b p-4">
                        <form onSubmit={filter} role="search" aria-label="Pencarian dan filter siswa" className="toa-filter-grid toa-filter-inline grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <label className={`toa-filter-search block text-xs font-medium text-slate-700 sm:col-span-2 ${canChooseSchool ? '' : 'xl:col-span-4'}`}>Nama atau NISN
                                <input type="search" maxLength={100} value={search} onChange={event => setSearch(event.target.value)} placeholder="Cari nama atau NISN" className="mt-1 block w-full min-w-0 rounded-lg border-slate-300 text-sm" />
                            </label>
                            {canChooseSchool && <label className="block text-xs font-medium text-slate-700 sm:col-span-2">Sekolah
                                <select value={schoolId} onChange={event => setSchoolId(event.target.value)} className="mt-1 block w-full min-w-0 rounded-lg border-slate-300 text-sm"><option value="">Semua sekolah</option>{schools.map(option => <option key={option.id} value={option.id}>{option.name} ({option.npsn})</option>)}</select>
                            </label>}
                            <label className="block text-xs font-medium text-slate-700">Kelas
                                <select value={grade} onChange={event => setGrade(event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua kelas</option><option value="6">Kelas 6</option><option value="9">Kelas 9</option><option value="12">Kelas 12</option></select>
                            </label>
                            <label className="block text-xs font-medium text-slate-700">Status akun
                                <select value={status} onChange={event => setStatus(event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua status akun</option><option value="active">Aktif</option><option value="pending">Menunggu persetujuan</option><option value="inactive">Nonaktif</option></select>
                            </label>
                            <label className="block text-xs font-medium text-slate-700">Aktivitas perangkat
                                <select value={activity} onChange={event => setActivity(event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua aktivitas</option><option value="online">Online (termasuk mengerjakan)</option><option value="offline">Offline</option><option value="working">Sedang mengerjakan</option></select>
                            </label>
                            <label className="block text-xs font-medium text-slate-700">Riwayat login
                                <select value={loginHistory} onChange={event => setLoginHistory(event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua riwayat login</option><option value="logged_in">Sudah pernah login</option><option value="never">Belum tercatat login</option></select>
                            </label>
                            <label className="block text-xs font-medium text-slate-700">Akses login
                                <select value={loginAccess} onChange={event => { const value = event.target.value; setLoginAccess(value); if (value === 'free') { setScheduleDate(''); setSessionNumber(''); } }} className="mt-1 block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua akses login</option><option value="free">Bebas login</option><option value="restricted">Terbatas pada sesi</option></select>
                            </label>
                            <label className="block text-xs font-medium text-slate-700">Tanggal sesi akses
                                <input type="date" value={scheduleDate} onChange={event => setScheduleDate(event.target.value)} disabled={loginAccess === 'free'} className="mt-1 block w-full min-w-0 rounded-lg border-slate-300 text-sm disabled:bg-slate-100 disabled:text-slate-400" />
                            </label>
                            <label className="block text-xs font-medium text-slate-700">Nomor sesi akses
                                <select value={sessionNumber} onChange={event => setSessionNumber(event.target.value)} disabled={loginAccess === 'free'} className="mt-1 block w-full rounded-lg border-slate-300 text-sm disabled:bg-slate-100 disabled:text-slate-400"><option value="">Semua sesi</option>{[1, 2, 3, 4].map(number => <option key={number} value={number}>Sesi {number}</option>)}</select>
                            </label>
                            <label className="block text-xs font-medium text-slate-700">Progres try out
                                <select value={examProgress} onChange={event => setExamProgress(event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300 text-sm"><option value="">Semua progres</option><option value="never">Belum ada pengerjaan</option><option value="in_progress">Ada yang sedang dikerjakan</option><option value="processing">Ada yang menunggu nilai</option><option value="submitted">Ada yang selesai</option></select>
                            </label>
                            <div className="toa-filter-actions col-span-full flex flex-wrap items-center gap-2">
                                <button disabled={filtering} className="rounded-lg bg-slate-900 px-5 py-2 text-sm font-semibold text-white disabled:opacity-50">{filtering ? 'Memuat…' : 'Terapkan filter'}</button>
                                <button type="button" disabled={filtering || !hasFilters} onClick={() => applyFilters(true)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-40">Reset filter</button>
                                <p className="text-xs text-slate-500">Filter diterapkan setelah tombol diklik.</p>
                            </div>
                        </form>
                        <p className="text-xs text-slate-500">Tanggal dan nomor sesi mengikuti pembatasan akses login siswa. Aktivitas mengikuti snapshot server; halaman ini tidak memperbarui hasil filter secara otomatis. Progres mencakup semua paket; siswa bisa memiliki status berbeda pada paket yang berbeda.</p>
                        <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap sm:items-center sm:gap-4">
                            <label className="flex min-h-11 items-center gap-2 text-xs font-semibold text-slate-800 sm:text-sm"><input type="checkbox" disabled={selectingAll || !students.total} checked={allSelected} onChange={event => selectAll(event.target.checked)} />{selectingAll ? "Memilih semua siswa…" : `Pilih semua siswa (${students.total})`}</label>
                            <label className="flex min-h-11 items-center gap-2 text-xs text-slate-700 sm:text-sm"><input type="checkbox" disabled={selectingAll || !students.data.length} checked={students.data.length > 0 && students.data.every(student => selected.includes(student.id))} onChange={event => setSelectedStudents(items => event.target.checked ? [...new Map([...items, ...students.data].map(student => [student.id, student])).values()] : items.filter(student => !students.data.some(item => item.id === student.id)))} />Pilih halaman ini ({students.data.length})</label>
                            <div className={`${selectedStudents.length ? 'col-span-2 flex' : 'hidden sm:flex'} flex-wrap items-center gap-2`}><StudentAccountActions bulk students={selectedStudents} />
                            <StudentLoginCardsButton students={selectedStudents} disabled={selectingAll} label={`Cetak kartu terpilih (${selectedStudents.length})`} /></div>
                        </div>
                        <p role="status" className="text-xs text-slate-600">{selectedStudents.length} siswa dipilih.<span className="hidden sm:inline"> Pilih semua mencakup seluruh halaman sesuai filter yang diterapkan.</span></p>
                        <InputError message={selectionError} />
                    </div>
                    <p className="px-5 py-3 text-xs text-slate-500">Status diperbarui manual melalui ikon refresh, dengan jeda 30 detik per siswa. Muat ulang halaman tetap mengikuti cache server; tidak ada refresh otomatis. Online berarti perangkat mengirim kabar dalam 5 menit terakhir; waktu login terakhir tidak menjamin perangkat masih terhubung.</p>
                    {students.data.length === 0 ? <p className="p-6 text-center sm:p-10 text-sm text-slate-500">Belum ada siswa yang sesuai filter.</p> : <div className="toa-record-region overflow-x-auto"><table role="table" className="toa-record-table min-w-full divide-y divide-slate-200 text-sm"><thead role="rowgroup" className="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500"><tr role="row"><th role="columnheader" className="px-5 py-3">Siswa</th><th role="columnheader" className="px-5 py-3">Kelas</th><th role="columnheader" className="px-5 py-3">Status</th><th role="columnheader" className="px-5 py-3">Aktivitas</th><th role="columnheader" className="px-5 py-3">Try Out</th><th role="columnheader" className="px-5 py-3">Akses login</th><th role="columnheader" className="px-5 py-3">Login terakhir</th><th role="columnheader" className="px-5 py-3">Terdaftar</th><th role="columnheader" className="px-5 py-3">Aksi</th></tr></thead><tbody role="rowgroup" className="divide-y divide-slate-100">{students.data.map((originalStudent) => {
                        const student = { ...originalStudent, ...presenceById[originalStudent.id] };
                        const pending = !student.is_active && !student.approved_at;
                        return <tr role="row" key={student.id} className={pending ? 'bg-amber-50/50' : ''}><td role="cell" data-label="Siswa" data-record-title="true" className="px-5 py-4"><label className="flex items-center gap-2 font-semibold text-slate-900"><input type="checkbox" aria-label={`Pilih ${student.name}`} checked={selected.includes(student.id)} disabled={selectingAll} onChange={event => setSelectedStudents(items => event.target.checked ? [...items.filter(item => item.id !== student.id), student] : items.filter(item => item.id !== student.id))} />{student.name}</label><p className="mt-1 font-mono text-xs text-slate-500">NISN {student.nisn || '-'}</p><p className="mt-1 text-xs text-slate-500">Email orang tua: {student.parent_email || '-'}</p>{canChooseSchool && student.school && <p className="mt-1 text-xs font-medium text-indigo-600">{student.school.name} · {student.school.npsn}</p>}</td><td role="cell" data-label="Kelas" className="px-5 py-4 text-slate-700">{student.grade_level ? `Kelas ${student.grade_level}` : '-'}</td><td role="cell" data-label="Status" className="px-5 py-4"><span className={`rounded-full px-2.5 py-1 text-xs font-semibold ${pending ? 'bg-amber-100 text-amber-800' : student.is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{pending ? 'Menunggu persetujuan' : student.is_active ? 'Aktif' : 'Nonaktif'}</span></td><td role="cell" data-label="Aktivitas" className="px-5 py-4"><StudentPresenceStatus student={student} onChecked={activity => setPresenceById(items => ({ ...items, [student.id]: activity }))} /></td><td role="cell" data-label="Try Out" className="px-5 py-4 text-slate-700">{student.completed_attempts_count} selesai<br /><span className="text-xs text-slate-500">{student.attempts_count} total</span></td><td role="cell" data-label="Akses login" data-record-wide="true" className="px-5 py-4"><StudentLoginAccessControl student={student} schedules={loginSchedules.filter(schedule => schedule.school_npsn === student.school?.npsn && schedule.grade_level === student.grade_level)} canManage={canManageLoginAccess} /></td><td role="cell" data-label="Login terakhir" className="px-5 py-4 text-slate-600">{formatDate(student.last_login_at)}</td><td role="cell" data-label="Terdaftar" className="px-5 py-4 text-slate-600">{formatDate(student.registered_at)}</td><td role="cell" data-label="Aksi" data-record-wide="true" className="space-y-2 px-5 py-4"><StudentAccountActions students={[student]} />{pending && <button type="button" onClick={() => router.patch(route('school.students.approve', student.id), {}, { preserveScroll: true })} className="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-500">Setujui Murid</button>}</td></tr>;
                    })}</tbody></table></div>}
                </section>

                <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center"><p className="text-sm text-slate-500">Menampilkan {students.from || 0}–{students.to || 0} dari {students.total} siswa.</p><div className="flex flex-wrap gap-2">{students.links.map((link, index) => <button key={index} disabled={!link.url} onClick={() => link.url && router.get(link.url, {}, { preserveState: true })} className={`rounded-lg border px-3 py-2 text-sm ${link.active ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-200 bg-white text-slate-600'} disabled:opacity-40`} dangerouslySetInnerHTML={{ __html: link.label }} />)}</div></div>
            </div>
            <Modal show={manualOpen} maxWidth="lg" onClose={() => !manual.processing && setManualOpen(false)}>
                <form onSubmit={createStudent} className="p-6">
                    <h2 className="text-lg font-semibold text-slate-900">Tambah siswa</h2>
                    <p className="mt-1 text-sm text-slate-500">{canChooseSchool ? schools.find((item) => item.id === Number(manual.data.school_id))?.name : school?.name}</p>
                    <div className="mt-5 space-y-4">
                        <label className="block text-sm font-medium text-slate-700">Nama lengkap<input required maxLength={255} value={manual.data.name} onChange={(event) => manual.setData('name', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" autoFocus /><InputError message={manual.errors.name} /></label>
                        <label className="block text-sm font-medium text-slate-700">NISN<input required type="text" inputMode="numeric" pattern="[0-9]{10}" maxLength={10} placeholder="10 digit, termasuk nol di depan" value={manual.data.nisn} onChange={(event) => manual.setData('nisn', event.target.value.replace(/\D/g, ''))} className="mt-1 block w-full rounded-lg border-slate-300 font-mono" /><InputError message={manual.errors.nisn} /></label>
                        <p className="rounded-lg bg-indigo-50 p-3 text-sm text-indigo-800">Kelas {targetSchool?.grade_level} otomatis mengikuti jenjang sekolah.</p>
                        <label className="block text-sm font-medium text-slate-700">Password siswa<input required type="text" autoComplete="off" minLength={6} maxLength={72} value={manual.data.password} onChange={(event) => manual.setData('password', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" placeholder="Minimal 6 karakter yang mudah diingat siswa" /><InputError message={manual.errors.password} /></label>
                        <label className="block text-sm font-medium text-slate-700">Email orang tua <span className="font-normal text-slate-400">(opsional)</span><input type="email" maxLength={255} value={manual.data.parent_email} onChange={(event) => manual.setData('parent_email', event.target.value)} className="mt-1 block w-full rounded-lg border-slate-300" /><InputError message={manual.errors.parent_email} /></label>
                        <InputError message={manual.errors.school_id} />
                    </div>
                    <div className="mt-6 flex justify-end gap-3"><button type="button" disabled={manual.processing} onClick={() => setManualOpen(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Batal</button><button disabled={manual.processing} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{manual.processing ? 'Menyimpan...' : 'Buat Akun Siswa'}</button></div>
                </form>
            </Modal>
            <Modal show={importOpen} maxWidth="lg" onClose={() => !upload.processing && setImportOpen(false)}>
                <form onSubmit={importStudents} className="p-6">
                    <h2 className="text-lg font-semibold text-slate-900">Impor siswa dari Excel</h2>
                    <p className="mt-2 text-sm leading-6 text-slate-500">Isi kolom nisn, nama, dan password pada template, dengan NISN di sebelah kiri nama. Kelas otomatis mengikuti jenjang sekolah. Maksimal 1.000 siswa dan 5 MB per file. NISN harus tetap 10 digit. Baris yang tidak valid atau duplikat akan dilaporkan.</p>
                    <a href={studentTemplateUrl} className="mt-3 inline-block text-sm font-semibold text-indigo-700 underline">Unduh template Excel</a>
                    <label className="mt-5 block text-sm font-medium text-slate-700">File Excel (.xlsx atau .xls)<input required type="file" accept=".xlsx,.xls" onChange={(event) => upload.setData('file', event.target.files?.[0] || null)} className="mt-2 block w-full rounded-lg border border-slate-300 p-2 text-sm" /><InputError message={upload.errors.file} /></label>
                    <InputError message={upload.errors.school_id} />
                    {upload.progress && <p className="mt-3 text-sm text-indigo-700">Mengunggah {upload.progress.percentage}%</p>}
                    <div className="mt-6 flex justify-end gap-3"><button type="button" disabled={upload.processing} onClick={() => setImportOpen(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Batal</button><button disabled={upload.processing || !upload.data.file} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{upload.processing ? 'Memproses...' : 'Unggah dan Buat Akun'}</button></div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}

function SummaryCard({ label, value, tone = 'indigo' }: { label: string; value: number; tone?: 'indigo' | 'emerald' | 'amber' | 'slate' }) {
    const colors = { indigo: 'text-indigo-700', emerald: 'text-emerald-700', amber: 'text-amber-700', slate: 'text-slate-700' };
    return <div className="toa-panel rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"><p className="text-sm text-slate-500">{label}</p><p className={`mt-2 text-3xl font-bold ${colors[tone]}`}>{value}</p></div>;
}

function formatDate(value?: string | null): string {
    return value ? new Date(value).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short' }) : 'Belum pernah';
}

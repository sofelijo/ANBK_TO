import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import InputError from '@/Components/InputError';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type Person = { id: number; name: string; student_identifier?: string | null };
type Submission = {
    id: number; assessment: { title: string }; school: { name: string; npsn: string };
    requester: Person | null; reviewer: Person | null; students: Person[];
    status: 'pending' | 'approved' | 'rejected'; reason: string; review_note: string | null;
    created_at: string; reviewed_at: string | null; evidence_url: string | null;
};
type Props = {
    isAdmin: boolean; selectedAssessmentId: number;
    assessments: { id: number; title: string; grade_level: number }[];
    students: (Person & { status: string })[];
    filters: { search: string; status: string };
    submissions: { total: number; from: number | null; to: number | null; data: Submission[]; prev_page_url: string | null; next_page_url: string | null; current_page: number; last_page: number };
};
const field = 'mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500';
const labels = { pending: 'Menunggu persetujuan', approved: 'Disetujui', rejected: 'Ditolak' };
const date = (value: string) => new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value));

function Review({ submission }: { submission: Submission }) {
    const form = useForm({ status: 'approved', review_note: '' });
    const [decision, setDecision] = useState<'approved' | 'rejected' | null>(null);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.patch(route('retakes.review', submission.id), { preserveScroll: true });
    };
    return <div className="mt-4 border-t border-slate-100 pt-4">
        {!decision ? <div className="flex flex-wrap gap-2">
            <button type="button" onClick={() => { form.setData('status', 'approved'); setDecision('approved'); }} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white">Setujui pengajuan</button>
            <button type="button" onClick={() => { form.setData('status', 'rejected'); setDecision('rejected'); }} className="rounded-lg border border-rose-200 px-4 py-2 text-sm font-semibold text-rose-700">Tolak pengajuan</button>
        </div> : <form onSubmit={submit} className="space-y-3">
            <p className="text-sm font-semibold">{decision === 'approved' ? `Setujui try out ulang untuk ${submission.students.length} siswa? Pengerjaan lama akan diarsipkan. Siswa tetap memerlukan periode paket dan jadwal yang berlaku.` : 'Tolak pengajuan try out ulang ini?'}</p>
            <label className="block text-sm">Catatan keputusan {decision === 'rejected' ? '(wajib)' : '(opsional)'}
                <textarea className={field} value={form.data.review_note} onChange={event => form.setData('review_note', event.target.value)} required={decision === 'rejected'} maxLength={5000} rows={3} />
            </label>
            <InputError message={form.errors.review_note} /><InputError message={form.errors.status} />
            <div className="flex gap-2"><button disabled={form.processing} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{form.processing ? 'Menyimpan…' : 'Konfirmasi keputusan'}</button>
                <button type="button" disabled={form.processing} onClick={() => { setDecision(null); form.clearErrors(); }} className="rounded-lg border px-4 py-2 text-sm">Batal</button></div>
        </form>}
    </div>;
}

export default function Index({ isAdmin, selectedAssessmentId, assessments, students, submissions, filters }: Props) {
    const form = useForm<{ assessment_id: number; student_ids: number[]; reason: string; evidence: File | null }>({ assessment_id: selectedAssessmentId, student_ids: [], reason: '', evidence: null });
    const [search, setSearch] = useState('');
    const [requestSearch, setRequestSearch] = useState(filters.search);
    const [status, setStatus] = useState(filters.status);
    const filterRequests = (event: FormEvent) => {
        event.preventDefault();
        router.get(route('retakes.index'), { search: requestSearch, status, ...(selectedAssessmentId ? { assessment_id: selectedAssessmentId } : {}) }, { preserveState: true, preserveScroll: true });
    };
    const resetFilters = () => {
        setRequestSearch('');
        setStatus('');
        router.get(route('retakes.index'), selectedAssessmentId ? { assessment_id: selectedAssessmentId } : {}, { preserveState: true, preserveScroll: true });
    };
    const visible = students.filter(student => `${student.name} ${student.student_identifier ?? ''}`.toLowerCase().includes(search.toLowerCase()));
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('retakes.store'), { preserveScroll: true, onSuccess: () => { form.reset('student_ids', 'reason', 'evidence'); const input = document.getElementById('retake-evidence') as HTMLInputElement | null; if (input) input.value = ''; } });
    };
    const selectPackage = (id: number) => {
        form.setData(data => ({ ...data, assessment_id: id, student_ids: [] }));
        form.clearErrors();
        setSearch('');
        router.get(route('retakes.index'), { search: filters.search, status: filters.status, ...(id ? { assessment_id: id } : {}) }, { preserveState: true, preserveScroll: true });
    };
    return <AuthenticatedLayout header={<div><p className="text-sm font-medium text-emerald-600">Pelaksanaan</p><h1 className="mt-1 text-2xl font-bold text-slate-900">Pengajuan Try Out Ulang</h1><p className="mt-1 text-sm text-slate-500">{isAdmin ? 'Tinjau kendala siswa dan putuskan pengajuan sekolah.' : 'Ajukan pengerjaan ulang untuk siswa yang mengalami kendala.'}</p></div>}>
        <Head title="Pengajuan Try Out Ulang" />
        <div className="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">
            {!isAdmin && <form onSubmit={submit} className="space-y-5 rounded-xl border border-slate-200 bg-white p-4 sm:p-6">
                <h2 className="text-lg font-bold">Buat pengajuan</h2>
                <p className="text-sm text-slate-500">Maksimal 500 siswa per pengajuan. Setelah disetujui, siswa bisa mulai kembali sesuai periode paket dan jadwal sekolah. Riwayat sebelumnya disimpan sebagai arsip.</p>
                <label className="block text-sm font-medium">1. Pilih paket
                    <select value={form.data.assessment_id || ''} onChange={event => selectPackage(Number(event.target.value))} required className={field}>
                        <option value="">Pilih paket try out</option>{assessments.map(assessment => <option key={assessment.id} value={assessment.id}>{assessment.title} · Kelas {assessment.grade_level}</option>)}
                    </select>
                </label><InputError message={form.errors.assessment_id} />
                {selectedAssessmentId > 0 && <fieldset className="space-y-3"><legend className="text-sm font-medium">2. Pilih siswa ({form.data.student_ids.length} dipilih)</legend>
                    <p className="text-xs text-slate-500">Daftar menampilkan siswa yang sudah mulai mengerjakan paket ini dan belum memiliki pengajuan tertunda.</p>
                    <input aria-label="Cari siswa" type="search" value={search} onChange={event => setSearch(event.target.value)} placeholder="Cari nama atau nomor siswa…" className={field} />
                    <div className="flex flex-wrap gap-3 text-sm"><button type="button" className="font-semibold text-indigo-700" onClick={() => form.setData('student_ids', Array.from(new Set([...form.data.student_ids, ...visible.map(student => student.id)])).slice(0, 500))}>Pilih semua hasil pencarian</button><button type="button" onClick={() => form.setData('student_ids', [])} className="text-slate-600">Bersihkan pilihan</button></div>
                    <div className="max-h-72 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                        {visible.length === 0 && <p className="p-4 text-sm text-slate-500">Tidak ada siswa yang dapat dipilih.</p>}
                        {visible.map(student => <label key={student.id} className="flex cursor-pointer items-center gap-3 p-3 hover:bg-slate-50"><input type="checkbox" checked={form.data.student_ids.includes(student.id)} disabled={!form.data.student_ids.includes(student.id) && form.data.student_ids.length >= 500} onChange={event => form.setData('student_ids', event.target.checked ? [...form.data.student_ids, student.id] : form.data.student_ids.filter(id => id !== student.id))} className="rounded border-slate-300 text-indigo-600" /><span className="text-sm"><span className="font-medium">{student.name}</span><span className="ml-2 text-slate-500">{student.student_identifier ?? 'Tanpa nomor'} · {student.status === 'in_progress' ? 'Sedang mengerjakan' : student.status === 'processing' ? 'Sedang dinilai' : 'Selesai'}</span></span></label>)}
                    </div>
                </fieldset>}
                <InputError message={form.errors.student_ids} />
                {Object.entries(form.errors).filter(([key]) => key.startsWith('student_ids.')).map(([key, message]) => <InputError key={key} message={message} />)}
                <label className="block text-sm font-medium">3. Alasan pengajuan (wajib)<textarea required rows={4} maxLength={5000} value={form.data.reason} onChange={event => form.setData('reason', event.target.value)} className={field} placeholder="Jelaskan kendala yang dialami siswa dan alasan perlu mengerjakan ulang." /></label>
                <InputError message={form.errors.reason} />
                <label className="block text-sm font-medium">4. Bukti pendukung (opsional)<input id="retake-evidence" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" onChange={event => form.setData('evidence', event.target.files?.[0] ?? null)} className="mt-2 block w-full text-sm" /><span className="mt-1 block text-xs text-slate-500">JPG, PNG, WebP, atau PDF, maksimal 10 MB.</span></label>
                <InputError message={form.errors.evidence} />
                {form.progress && <p className="text-sm text-slate-500">Mengunggah {form.progress.percentage}%</p>}
                <button disabled={form.processing || !selectedAssessmentId || form.data.student_ids.length === 0} className="rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white disabled:opacity-50">{form.processing ? 'Mengirim…' : 'Kirim pengajuan'}</button>
            </form>}
            <section className="overflow-hidden rounded-xl border border-slate-200 bg-white">
                <div className="space-y-3 border-b border-slate-200 p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="font-bold text-slate-900">{isAdmin ? 'Daftar pengajuan sekolah' : 'Riwayat pengajuan sekolah'}</h2>
                        <span className="text-xs text-slate-500">{submissions.total} pengajuan</span>
                    </div>
                    <form onSubmit={filterRequests} className="flex flex-col gap-2 sm:flex-row sm:items-end">
                        <label className="min-w-0 flex-1 text-xs font-medium text-slate-600">Cari pengajuan
                            <input type="search" value={requestSearch} onChange={event => setRequestSearch(event.target.value)} placeholder="Sekolah, NPSN, paket, pengaju, alasan, atau #nomor…" className={field} maxLength={200} />
                        </label>
                        <label className="text-xs font-medium text-slate-600">Status
                            <select value={status} onChange={event => setStatus(event.target.value)} className={field}>
                                <option value="">Semua status</option>{Object.entries(labels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                            </select>
                        </label>
                        <button className="min-h-10 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Cari</button>
                        {(filters.search || filters.status || requestSearch || status) && <button type="button" onClick={resetFilters} className="min-h-10 rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-600">Reset</button>}
                    </form>
                </div>
                <div className="hidden grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)_10rem_5rem] gap-4 border-b border-slate-200 bg-slate-50 px-4 py-2 text-xs font-semibold text-slate-500 lg:grid"><span>Sekolah / Pengajuan</span><span>Paket / Waktu pengajuan</span><span>Status</span><span>Detail</span></div>
                {submissions.data.length === 0 && <div className="p-8 text-center text-sm text-slate-500"><p>{filters.search || filters.status ? 'Tidak ada pengajuan yang cocok dengan pencarian dan filter.' : 'Belum ada pengajuan try out ulang.'}</p>{(filters.search || filters.status) && <button type="button" onClick={resetFilters} className="mt-2 font-semibold text-indigo-700">Tampilkan semua pengajuan</button>}</div>}
                <div className="divide-y divide-slate-200">
                {submissions.data.map(submission => <details key={submission.id} className="group">
                    <summary className="grid cursor-pointer list-none grid-cols-1 items-center gap-2 px-4 py-3 hover:bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)_10rem_5rem] lg:gap-4 [&::-webkit-details-marker]:hidden">
                        <div className="min-w-0"><h3 className="break-words text-sm font-semibold text-slate-900">{submission.school.name}</h3><p className="mt-0.5 text-xs text-slate-500">#{submission.id} · {submission.students.length} siswa · NPSN {submission.school.npsn}</p></div>
                        <div className="min-w-0"><p className="break-words text-sm text-slate-700">{submission.assessment.title}</p><p className="mt-0.5 text-xs text-slate-500">{date(submission.created_at)}</p></div>
                        <span className={`w-fit rounded-full px-2 py-1 text-xs font-semibold ${submission.status === 'pending' ? 'bg-amber-50 text-amber-700' : submission.status === 'approved' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>{labels[submission.status]}</span>
                        <span className="text-xs font-semibold text-indigo-700"><span className="group-open:hidden">Lihat detail ↓</span><span className="hidden group-open:inline">Tutup ↑</span></span>
                    </summary>
                    <div className="border-t border-slate-100 bg-slate-50/50 px-4 pb-4 pt-3 sm:px-6">
                    <p className="text-xs text-slate-500">Diajukan oleh {submission.requester?.name ?? 'Operator'}</p>
                    <p className="mt-4 text-xs font-semibold uppercase text-slate-500">Alasan</p><p className="mt-1 whitespace-pre-wrap break-words text-sm text-slate-700">{submission.reason}</p>
                    <details className="mt-3 text-sm"><summary className="cursor-pointer font-semibold text-indigo-700">Lihat {submission.students.length} siswa</summary><ul className="mt-2 max-h-60 overflow-y-auto space-y-1 text-slate-600">{submission.students.map(student => <li key={student.id}>{student.name} {student.student_identifier && `(${student.student_identifier})`}</li>)}</ul></details>
                    {submission.evidence_url && <a href={submission.evidence_url} className="mt-3 inline-block text-sm font-semibold text-indigo-700">Unduh bukti pendukung</a>}
                    {submission.reviewed_at && <div className="mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-600"><p>{labels[submission.status]} oleh {submission.reviewer?.name ?? 'Admin'} · {date(submission.reviewed_at)}</p>{submission.review_note && <p className="mt-1 whitespace-pre-wrap break-words">{submission.review_note}</p>}{submission.status === 'approved' && <p className="mt-1">Siswa dapat mulai kembali sesuai periode paket dan jadwal sekolah.</p>}</div>}
                    {isAdmin && submission.status === 'pending' && <Review submission={submission} />}
                    </div>
                </details>)}
                </div>
                {submissions.last_page > 1 && <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-4 py-3 text-sm">{submissions.prev_page_url ? <Link href={submissions.prev_page_url}>← Sebelumnya</Link> : <span />}<span className="text-xs text-slate-500">{submissions.from}–{submissions.to} dari {submissions.total} · Halaman {submissions.current_page}/{submissions.last_page}</span>{submissions.next_page_url ? <Link href={submissions.next_page_url}>Berikutnya →</Link> : <span />}</div>}
            </section>
        </div>
    </AuthenticatedLayout>;
}
